<?php

namespace App\Services\Ai;

use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiModelTiers;
use App\Services\Ai\Pipeline\AiReservation;
use App\Services\Ai\Prompt\BuiltPrompt;
use App\Services\Ai\Tools\ToolTranscript;
use App\Services\Alerts\SuperAdminAlerter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MeteredOpenAiClient
{
    public function __construct(private SuperAdminAlerter $alerts, private AiCircuitBreaker $breaker)
    {
    }

    /**
     * One JSON chat call for a pipeline feature (4-01, docs/design/ai-pipeline.md).
     * It needs the reservation AiGate hands out, so it cannot be reached
     * without the consent, breaker and budget checks. The model comes from the
     * reservation's tier; the money was already taken from the ledger budgets,
     * so the older hourly call budget is not used here. One HTTP attempt: the
     * breaker and the caller decide about trying again.
     *
     * Logs carry the correlation id, step, tier and model only.
     *
     * The prompt is a BuiltPrompt, which only PromptBuilder can make (4-04).
     */
    public function chatJsonFor(AiReservation $reservation, BuiltPrompt $prompt, string $step, ?int $maxTokens = null): OpenAiCallResult
    {
        $messages = $prompt->messages;
        if (Cache::get('openai:circuit')) {
            throw new OpenAiCircuitOpenException('OpenAI circuit breaker is open.');
        }

        // Everything below up to the request is "not sent": the gate gives the estimate back.
        $apiKey = config('gocha.openai.api_key');
        if (! is_string($apiKey) || $apiKey === '') {
            throw new OpenAiNotSentException('OPENAI_API_KEY is not configured.');
        }

        $url = rtrim((string) config('gocha.openai.base_url', 'https://api.openai.com/v1'), '/').'/chat/completions';
        if (! str_starts_with($url, 'https://api.openai.com/')) {
            throw new OpenAiNotSentException('OpenAI base URL is not allowlisted.');
        }

        // An embeddings reservation was priced for the embedding model, not for a chat.
        if ($reservation->tier === AiModelTiers::EMBEDDING) {
            throw new OpenAiNotSentException('An embeddings reservation cannot pay for a chat call.');
        }

        // The estimate was taken for a prompt of this size; a bigger one could cost more than was reserved.
        if (AiGate::promptBytes($messages) > $reservation->maxPromptBytes) {
            throw new OpenAiNotSentException('The prompt is larger than its budget reservation.');
        }

        // Never more output than the reservation paid for.
        $limit = $reservation->maxOutputTokens;
        if ($maxTokens !== null && $maxTokens > 0) {
            $limit = $limit > 0 ? min($limit, $maxTokens) : $maxTokens;
        }
        $body = [
            'model' => $reservation->model,
            'messages' => $messages,
            'response_format' => ['type' => 'json_object'],
            'max_completion_tokens' => $limit > 0 ? $limit : (int) config('gocha.openai.max_tokens', 400),
            'store' => false,
        ];
        // Only the cheap tier is known to take a temperature; reasoning models refuse one.
        if ($reservation->tier === AiModelTiers::CHEAP) {
            $body['temperature'] = 0.2;
        }

        $started = microtime(true);
        $response = $this->postWithRetry(
            fn () => Http::timeout((int) config('gocha.openai.timeout', 20))
                ->connectTimeout((int) config('gocha.openai.connect_timeout', 5))
                ->withToken($apiKey)
                ->acceptJson()
                ->post($url, $body),
            $reservation->correlationId,
            $step,
            1,
            (int) config('gocha.ai_pipeline.breaker.slow_ms', 12_000),
        );
        $latencyMs = (int) round((microtime(true) - $started) * 1000);

        $payload = $response->json();
        $content = data_get($payload, 'choices.0.message.content');
        $decoded = is_string($content) ? json_decode($content, true) : null;

        Log::info('gocha.openai.call', [
            'correlation_id' => $reservation->correlationId,
            'step' => $step,
            'model' => $reservation->model,
            'tier' => $reservation->tier,
        ]);

        // Tokens are read before the content is judged: a useless answer is still billed.
        $result = new OpenAiCallResult(
            is_array($decoded) ? $decoded : [],
            $reservation->model,
            (int) data_get($payload, 'usage.prompt_tokens', 0),
            (int) data_get($payload, 'usage.completion_tokens', 0),
            $latencyMs,
        );
        if (! is_array($decoded)) {
            throw new OpenAiUnusableAnswerException('OpenAI returned non-JSON content.', $result);
        }

        return $result;
    }

    /**
     * One chat call that may ask for tools (4-08, docs/design/ai-pipeline.md
     * section 16). Like chatJsonFor it needs the reservation only AiGate hands
     * out, and the prompt is a BuiltPrompt; the tool rounds so far come from a
     * ToolTranscript (the model's re-encoded calls and ToolResult::forModel()
     * answers only). `$tools` is ToolRegistry::definitions(); empty sends no
     * tools, so the model must answer. JSON mode, one call at a time, one HTTP
     * attempt.
     *
     * The answer's `json` is `['content' => string|null, 'toolCalls' =>
     * list<{id, name, arguments}>, 'finishReason' => string|null]` (at most
     * 4 calls are read). Logs carry
     * the correlation id, step, tier, model and the number of tool calls.
     *
     * @param  list<array<string, mixed>>  $tools
     */
    public function chatToolsFor(AiReservation $reservation, BuiltPrompt $prompt, ToolTranscript $transcript, array $tools, string $step, ?int $maxTokens = null): OpenAiCallResult
    {
        if (Cache::get('openai:circuit')) {
            throw new OpenAiCircuitOpenException('OpenAI circuit breaker is open.');
        }

        $apiKey = config('gocha.openai.api_key');
        if (! is_string($apiKey) || $apiKey === '') {
            throw new OpenAiNotSentException('OPENAI_API_KEY is not configured.');
        }

        $url = rtrim((string) config('gocha.openai.base_url', 'https://api.openai.com/v1'), '/').'/chat/completions';
        if (! str_starts_with($url, 'https://api.openai.com/')) {
            throw new OpenAiNotSentException('OpenAI base URL is not allowlisted.');
        }

        if ($reservation->tier === AiModelTiers::EMBEDDING) {
            throw new OpenAiNotSentException('An embeddings reservation cannot pay for a chat call.');
        }

        if (! $transcript->isComplete()) {
            throw new OpenAiNotSentException('Every tool call must be answered before the next request.');
        }

        // The estimate covers the prompt, the tool rounds and the definitions; nothing bigger is sent.
        if ($transcript->promptBytes($prompt, $tools) > $reservation->maxPromptBytes) {
            throw new OpenAiNotSentException('The prompt is larger than its budget reservation.');
        }

        $limit = $reservation->maxOutputTokens;
        if ($maxTokens !== null && $maxTokens > 0) {
            $limit = $limit > 0 ? min($limit, $maxTokens) : $maxTokens;
        }
        $body = [
            'model' => $reservation->model,
            'messages' => [...$prompt->messages, ...$transcript->messages()],
            'response_format' => ['type' => 'json_object'],
            'max_completion_tokens' => $limit > 0 ? $limit : (int) config('gocha.openai.max_tokens', 400),
            'store' => false,
        ];
        if ($tools !== []) {
            $body['tools'] = array_values($tools);
            $body['tool_choice'] = 'auto';
            $body['parallel_tool_calls'] = false;
        }
        if ($reservation->tier === AiModelTiers::CHEAP) {
            $body['temperature'] = 0.2;
        }

        $started = microtime(true);
        $response = $this->postWithRetry(
            fn () => Http::timeout((int) config('gocha.openai.timeout', 20))
                ->connectTimeout((int) config('gocha.openai.connect_timeout', 5))
                ->withToken($apiKey)
                ->acceptJson()
                ->post($url, $body),
            $reservation->correlationId,
            $step,
            1,
            (int) config('gocha.ai_pipeline.breaker.slow_ms', 12_000),
        );
        $latencyMs = (int) round((microtime(true) - $started) * 1000);

        $payload = $response->json();
        $content = data_get($payload, 'choices.0.message.content');
        $finishReason = data_get($payload, 'choices.0.finish_reason');
        $calls = [];
        foreach (array_slice((array) (data_get($payload, 'choices.0.message.tool_calls') ?? []), 0, 4) as $call) {
            if (! is_array($call)) {
                continue;
            }
            $calls[] = [
                'id' => $call['id'] ?? null,
                'name' => data_get($call, 'function.name'),
                'arguments' => data_get($call, 'function.arguments'),
            ];
        }
        // Tools that were not offered cannot be asked for.
        if ($tools === []) {
            $calls = [];
        }

        Log::info('gocha.openai.call', [
            'correlation_id' => $reservation->correlationId,
            'step' => $step,
            'model' => $reservation->model,
            'tier' => $reservation->tier,
            'tool_calls' => count($calls),
        ]);

        $usable = (is_string($content) && trim($content) !== '') || $calls !== [];
        $result = new OpenAiCallResult(
            [
                'content' => is_string($content) ? $content : null,
                'toolCalls' => $calls,
                // "length" when the answer was cut at max_completion_tokens (4-08 review, M1).
                'finishReason' => is_string($finishReason) ? $finishReason : null,
            ],
            $reservation->model,
            (int) data_get($payload, 'usage.prompt_tokens', 0),
            (int) data_get($payload, 'usage.completion_tokens', 0),
            $latencyMs,
        );
        if (! $usable) {
            throw new OpenAiUnusableAnswerException('OpenAI returned neither an answer nor a tool call.', $result);
        }

        return $result;
    }

    /**
     * One embeddings call for a pipeline feature (4-03, docs/design/ai-retrieval.md).
     * Like chatJsonFor it needs the reservation only AiGate hands out
     * (AiGate::runEmbedding), so consent, the breaker and the money budgets were
     * checked and the call is in the ledger. One HTTP attempt.
     *
     * The answer's `json` is `['vectors' => list<list<float>>]`, one vector per
     * input in the same order. Logs carry the correlation id, step, model and
     * the number of inputs only: never the texts or the vectors.
     *
     * @param  list<string>  $inputs
     */
    public function embeddingsFor(AiReservation $reservation, array $inputs, string $step, ?int $dimensions = null): OpenAiCallResult
    {
        if (Cache::get('openai:circuit')) {
            throw new OpenAiCircuitOpenException('OpenAI circuit breaker is open.');
        }

        $apiKey = config('gocha.openai.api_key');
        if (! is_string($apiKey) || $apiKey === '') {
            throw new OpenAiNotSentException('OPENAI_API_KEY is not configured.');
        }

        $url = rtrim((string) config('gocha.openai.base_url', 'https://api.openai.com/v1'), '/').'/embeddings';
        if (! str_starts_with($url, 'https://api.openai.com/')) {
            throw new OpenAiNotSentException('OpenAI base URL is not allowlisted.');
        }

        // A chat reservation was priced for a chat model and would send that model here.
        if ($reservation->tier !== AiModelTiers::EMBEDDING) {
            throw new OpenAiNotSentException('An embeddings call needs an embeddings reservation.');
        }

        $inputs = array_values($inputs);
        foreach ($inputs as $input) {
            if (! is_string($input) || trim($input) === '') {
                throw new OpenAiNotSentException('An embeddings input is empty.');
            }
        }
        if ($inputs === [] || AiGate::inputBytes($inputs) > $reservation->maxPromptBytes) {
            throw new OpenAiNotSentException('The embeddings input is larger than its budget reservation.');
        }

        $body = ['model' => $reservation->model, 'input' => $inputs, 'encoding_format' => 'float'];
        if ($dimensions !== null && $dimensions > 0) {
            $body['dimensions'] = $dimensions;
        }

        $started = microtime(true);
        $response = $this->postWithRetry(
            fn () => Http::timeout((int) config('gocha.openai.timeout', 20))
                ->connectTimeout((int) config('gocha.openai.connect_timeout', 5))
                ->withToken($apiKey)
                ->acceptJson()
                ->post($url, $body),
            $reservation->correlationId,
            $step,
            1,
            (int) config('gocha.ai_pipeline.breaker.slow_ms', 12_000),
        );
        $latencyMs = (int) round((microtime(true) - $started) * 1000);

        $payload = $response->json();
        $vectors = [];
        $usable = is_array($payload) && is_array($payload['data'] ?? null) && count($payload['data']) === count($inputs);
        if ($usable) {
            foreach ($payload['data'] as $position => $row) {
                $vector = is_array($row) ? ($row['embedding'] ?? null) : null;
                $index = is_array($row) && is_int($row['index'] ?? null) ? $row['index'] : $position;
                if (! is_array($vector) || $vector === [] || ($dimensions !== null && $dimensions > 0 && count($vector) !== $dimensions)
                    || $index < 0 || $index >= count($inputs) || isset($vectors[$index])) {
                    $usable = false;
                    break;
                }
                foreach ($vector as $value) {
                    if (! is_int($value) && ! is_float($value)) {
                        $usable = false;
                        break 2;
                    }
                }
                $vectors[$index] = array_map('floatval', array_values($vector));
            }
            ksort($vectors);
        }

        Log::info('gocha.openai.call', [
            'correlation_id' => $reservation->correlationId,
            'step' => $step,
            'model' => $reservation->model,
            'tier' => $reservation->tier,
            'inputs' => count($inputs),
        ]);

        // Tokens are read before the answer is judged: a useless answer is still billed.
        $tokens = (int) (data_get($payload, 'usage.prompt_tokens') ?? data_get($payload, 'usage.total_tokens', 0));
        $result = new OpenAiCallResult(
            ['vectors' => $usable ? array_values($vectors) : []],
            $reservation->model,
            $tokens,
            0,
            $latencyMs,
        );
        if (! $usable) {
            throw new OpenAiUnusableAnswerException('OpenAI returned unusable embeddings.', $result);
        }

        return $result;
    }

    /**
     * @param  BuiltPrompt  $prompt  only PromptBuilder makes one (4-04)
     * @param  string|null  $budget  null = the shared chat budget (opens the circuit when spent);
     *                               'transcript_translation' = its own hourly budget (2-08) that never opens it
     * @return array<string, mixed>
     */
    public function chatJson(BuiltPrompt $prompt, string $correlationId, string $step, ?int $maxTokens = null, ?string $budget = null): array
    {
        $content = $this->chatCompletion($prompt->messages, $correlationId, $step, $maxTokens, true, $budget);
        $decoded = json_decode($content, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('OpenAI returned non-JSON content.');
        }

        return $decoded;
    }

    /**
     * @param  BuiltPrompt  $prompt  only PromptBuilder makes one (4-04)
     */
    public function chatText(BuiltPrompt $prompt, string $correlationId, string $step, ?int $maxTokens = null): string
    {
        return $this->chatCompletion($prompt->messages, $correlationId, $step, $maxTokens, false);
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     */
    private function chatCompletion(
        array $messages,
        string $correlationId,
        string $step,
        ?int $maxTokens,
        bool $jsonMode,
        ?string $budgetName = null,
    ): string {
        if (Cache::get('openai:circuit')) {
            throw new OpenAiCircuitOpenException('OpenAI circuit breaker is open.');
        }

        if ($budgetName === 'transcript_translation') {
            $newCount = $this->reserve(
                'openai:transcript-translate:calls:',
                (int) config('gocha.transcription.translation_hourly_budget', 120),
                false,
                'openai-transcript-translate-budget',
                $correlationId,
            );
        } else {
            $newCount = $this->reserve(
                'openai:calls:',
                (int) config('gocha.openai.hourly_budget', 80),
                true,
                'openai-budget',
                $correlationId,
            );
        }
        $hourKey = 'openai:calls:'.now()->format('YmdH');

        $apiKey = config('gocha.openai.api_key');
        if (! is_string($apiKey) || $apiKey === '') {
            throw new RuntimeException('OPENAI_API_KEY is not configured.');
        }

        $model = (string) config('gocha.openai.model', 'gpt-4o-mini');
        $url = rtrim((string) config('gocha.openai.base_url', 'https://api.openai.com/v1'), '/').'/chat/completions';
        if (! str_starts_with($url, 'https://api.openai.com/')) {
            throw new RuntimeException('OpenAI base URL is not allowlisted.');
        }

        $body = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => 0.4,
            'max_tokens' => $maxTokens ?? (int) config('gocha.openai.max_tokens', 400),
        ];
        if ($jsonMode) {
            $body['response_format'] = ['type' => 'json_object'];
            $body['temperature'] = 0.2;
        }

        $response = $this->postWithRetry(
            fn () => Http::timeout((int) config('gocha.openai.timeout', 20))
                ->connectTimeout((int) config('gocha.openai.connect_timeout', 5))
                ->withToken($apiKey)
                ->acceptJson()
                ->post($url, $body),
            $correlationId,
            $step,
        );

        $baseline = (int) config('gocha.openai.hourly_baseline', 40);
        if ($budgetName === null && $baseline > 0 && $newCount > (int) ceil($baseline * 1.5)) {
            if (Cache::add('openai:alert:spike:'.$hourKey, 1, now()->endOfHour())) {
                $this->alerts->send(
                    'catch-up',
                    'openai-spike',
                    'OpenAI usage is '.$newCount.' calls this hour, above 1.5 times the baseline of '.$baseline.'.',
                    'none',
                    $correlationId,
                );
            }
        }

        $payload = $response->json();
        $content = data_get($payload, 'choices.0.message.content');
        if (! is_string($content) || trim($content) === '') {
            throw new RuntimeException('OpenAI returned an empty completion.');
        }

        Log::info('gocha.openai.call', [
            'correlation_id' => $correlationId,
            'step' => $step,
            'model' => $model,
            'hour_count' => $newCount,
        ]);

        return trim($content);
    }

    /**
     * Speech to text for one recording (2-08). Separate hourly budget from the
     * chat completions above, so voice notes can never starve translation or
     * Catch Up, and reaching it does not open the shared circuit breaker. An
     * open circuit (from the chat budget or an outage) still stops it.
     *
     * Logs carry the correlation id, step and model only: never audio or text.
     *
     * @return array{text: string, language: string|null}
     */
    public function transcribe(string $localPath, string $fileName, string $correlationId, string $step = 'voice-transcribe'): array
    {
        if (Cache::get('openai:circuit')) {
            throw new OpenAiCircuitOpenException('OpenAI circuit breaker is open.');
        }

        // Counted before the call (a slow or failed upload still costs).
        $hourCount = $this->reserve(
            'openai:transcribe:calls:',
            (int) config('gocha.transcription.hourly_budget', 120),
            false,
            'openai-transcribe-budget',
            $correlationId,
        );

        $apiKey = config('gocha.openai.api_key');
        if (! is_string($apiKey) || $apiKey === '') {
            throw new RuntimeException('OPENAI_API_KEY is not configured.');
        }

        $model = (string) config('gocha.transcription.model', 'gpt-transcribe');
        $url = rtrim((string) config('gocha.openai.base_url', 'https://api.openai.com/v1'), '/').'/audio/transcriptions';
        if (! str_starts_with($url, 'https://api.openai.com/')) {
            throw new RuntimeException('OpenAI base URL is not allowlisted.');
        }

        $response = $this->postWithRetry(
            function () use ($apiKey, $url, $model, $localPath, $fileName) {
                $stream = fopen($localPath, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Recording could not be opened.');
                }

                return Http::timeout((int) config('gocha.transcription.timeout', 60))
                    ->connectTimeout((int) config('gocha.openai.connect_timeout', 5))
                    ->withToken($apiKey)
                    ->acceptJson()
                    ->attach('file', $stream, $fileName)
                    ->post($url, ['model' => $model]);
            },
            $correlationId,
            $step,
            // One attempt: the job must end well inside the queue's retry_after (90 s).
            1,
        );

        $payload = $response->json();
        $text = data_get($payload, 'text');
        if (! is_string($text)) {
            throw new RuntimeException('OpenAI returned no transcript.');
        }
        // gpt-transcribe: languages[{code}]; older models with verbose_json: language.
        $language = data_get($payload, 'languages.0.code') ?? data_get($payload, 'language');

        Log::info('gocha.openai.call', [
            'correlation_id' => $correlationId,
            'step' => $step,
            'model' => $model,
            'hour_count' => $hourCount,
        ]);

        return [
            'text' => trim($text),
            'language' => is_string($language) && $language !== '' ? $language : null,
        ];
    }

    /**
     * One Structured Outputs call (3-05, business extraction). The answer must
     * match $schema (strict json_schema); a refusal, a cut-off answer or
     * anything that is not a JSON object throws OpenAiInvalidOutputException
     * and is discarded. The caller still validates every field in code.
     *
     * Own hourly budget (`openai:business-extract:calls:`) that never opens
     * the shared circuit; an open circuit still stops it. One HTTP attempt.
     * No tools are sent, and nothing is stored on OpenAI's side (`store: false`).
     * Logs carry the correlation id, step and model only.
     *
     * The prompt is a BuiltPrompt (only PromptBuilder makes one, 4-04); the
     * schema and its name come from its PromptSpec.
     *
     * @return array<string, mixed>
     */
    public function structuredJson(BuiltPrompt $prompt, string $model, string $correlationId, string $step): array
    {
        $messages = $prompt->messages;
        $schema = $prompt->spec->schema;
        $schemaName = (string) $prompt->spec->schemaName;
        if ($schema === null) {
            throw new RuntimeException('A Structured Outputs call needs a prompt with a schema.');
        }

        if (Cache::get('openai:circuit')) {
            throw new OpenAiCircuitOpenException('OpenAI circuit breaker is open.');
        }

        $config = (array) config('gocha.business_extraction');
        $hourCount = $this->reserve(
            'openai:business-extract:calls:',
            (int) ($config['hourly_budget'] ?? 60),
            false,
            'openai-business-extract-budget',
            $correlationId,
            'business-extraction',
        );

        $apiKey = config('gocha.openai.api_key');
        if (! is_string($apiKey) || $apiKey === '') {
            throw new RuntimeException('OPENAI_API_KEY is not configured.');
        }

        $url = rtrim((string) config('gocha.openai.base_url', 'https://api.openai.com/v1'), '/').'/chat/completions';
        if (! str_starts_with($url, 'https://api.openai.com/')) {
            throw new RuntimeException('OpenAI base URL is not allowlisted.');
        }

        $body = [
            'model' => $model,
            'messages' => $messages,
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => ['name' => $schemaName, 'strict' => true, 'schema' => $schema],
            ],
            'max_completion_tokens' => (int) ($config['max_output_tokens'] ?? 12000),
            'store' => false,
        ];
        $effort = trim((string) ($config['reasoning_effort'] ?? ''));
        if ($effort !== '') {
            $body['reasoning_effort'] = $effort;
        }

        $response = $this->postWithRetry(
            fn () => Http::timeout((int) ($config['timeout'] ?? 70))
                ->connectTimeout((int) config('gocha.openai.connect_timeout', 5))
                ->withToken($apiKey)
                ->acceptJson()
                ->post($url, $body),
            $correlationId,
            $step,
            // One attempt: the job must end well inside the queue's retry_after (90 s).
            1,
        );

        Log::info('gocha.openai.call', [
            'correlation_id' => $correlationId,
            'step' => $step,
            'model' => $model,
            'hour_count' => $hourCount,
        ]);

        $payload = $response->json();
        $refusal = data_get($payload, 'choices.0.message.refusal');
        if (is_string($refusal) && trim($refusal) !== '') {
            throw new OpenAiInvalidOutputException(OpenAiInvalidOutputException::REFUSED);
        }
        if (data_get($payload, 'choices.0.finish_reason') !== 'stop') {
            throw new OpenAiInvalidOutputException(OpenAiInvalidOutputException::INCOMPLETE);
        }
        $content = data_get($payload, 'choices.0.message.content');
        $decoded = is_string($content) ? json_decode($content, true, 64) : null;
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new OpenAiInvalidOutputException(OpenAiInvalidOutputException::NOT_JSON);
        }

        return $decoded;
    }

    /**
     * Take one call from an hourly budget: increment first (atomic), then
     * compare, so parallel workers cannot both pass the last slot. A call that
     * fails afterwards still counts. Only the shared chat budget opens the
     * circuit breaker; the 2-08 budgets just refuse until the hour ends.
     */
    private function reserve(string $prefix, int $budget, bool $opensCircuit, string $operation, string $correlationId, ?string $area = null): int
    {
        $hourKey = $prefix.now()->format('YmdH');
        Cache::add($hourKey, 0, now()->endOfHour());
        $count = (int) Cache::increment($hourKey);
        if ($count <= $budget) {
            return $count;
        }

        if ($opensCircuit) {
            Cache::put('openai:circuit', 1, now()->endOfHour());
        }
        if ($opensCircuit || Cache::add('openai:alert:'.$operation.':'.$hourKey, 1, now()->endOfHour())) {
            $this->alerts->send(
                $area ?? ($opensCircuit ? 'catch-up' : 'transcription'),
                $operation,
                'OpenAI hourly budget of '.$budget.' calls ('.$operation.') was reached.'
                    .($opensCircuit ? ' Circuit breaker is open until the hour ends.' : ' These calls stop until the hour ends.'),
                'none',
                $correlationId,
            );
        }

        throw new OpenAiBudgetExceededException('OpenAI hourly budget reached ('.$operation.').');
    }

    /**
     * Every OpenAI request goes through here. While the pipeline flag is on the
     * circuit breaker is asked first and told how the call ended; with the flag
     * off it is inert and this is the plain retry loop.
     *
     * @param  \Closure(): Response  $send
     * @param  int|null  $slowMs  a call slower than this counts as slow (null: latency is not judged)
     */
    private function postWithRetry(
        \Closure $send,
        string $correlationId,
        string $step,
        int $attempts = 3,
        ?int $slowMs = null,
    ): Response {
        if (! $this->breaker->active()) {
            return $this->sendWithRetry($send, $correlationId, $step, $attempts);
        }

        $admission = $this->breaker->admit();
        if ($admission === AiCircuitBreaker::REFUSED) {
            throw new OpenAiCircuitOpenException('OpenAI circuit breaker is open.');
        }

        $started = microtime(true);
        try {
            $response = $this->sendWithRetry($send, $correlationId, $step, $attempts);
        } catch (OpenAiHttpException $e) {
            // Only OpenAI's invalid_api_key opens the breaker at once. Other 401/403 answers
            // count as ordinary failures. A request we built wrongly (400, 404, 422) says
            // nothing about their health.
            if ($e->isKeyRejected()) {
                $this->breaker->recordFailure(true);
            } elseif ($e->isAuth() || $e->isProviderFault()) {
                $this->breaker->recordFailure();
            }

            throw $e;
        } catch (ConnectionException $e) {
            $this->breaker->recordFailure();

            throw $e;
        } finally {
            // A probe whose outcome decided nothing (a 400, an error before sending) must
            // not hold the slot until it expires: the next caller may probe.
            if ($admission === AiCircuitBreaker::PROBE) {
                $this->breaker->releaseProbe();
            }
        }

        $this->breaker->recordSuccess((int) round((microtime(true) - $started) * 1000), $slowMs);

        return $response;
    }

    /**
     * @param  \Closure(): Response  $send
     */
    private function sendWithRetry(
        \Closure $send,
        string $correlationId,
        string $step,
        int $attempts = 3,
    ): Response {
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $send();

                if ($response->successful()) {
                    return $response;
                }

                $status = $response->status();
                Log::warning('gocha.openai.http', [
                    'correlation_id' => $correlationId,
                    'step' => $step,
                    'attempt' => $attempt,
                    'status' => $status,
                ]);

                if (in_array($status, [401, 403], true)) {
                    // The code only (e.g. invalid_api_key); the message can echo part of the key.
                    $code = OpenAiHttpException::codeFrom($response->json());
                    throw new OpenAiHttpException(
                        $code === 'invalid_api_key' ? 'OpenAI rejected the API key.' : 'OpenAI refused the request (HTTP '.$status.').',
                        $status,
                        $code,
                    );
                }

                if (! in_array($status, [408, 429, 502, 503, 504], true) || $attempt === $attempts) {
                    throw new OpenAiHttpException('OpenAI HTTP '.$status, $status, OpenAiHttpException::codeFrom($response->json()));
                }
            } catch (ConnectionException $e) {
                $lastError = $e;
                Log::warning('gocha.openai.timeout', [
                    'correlation_id' => $correlationId,
                    'step' => $step,
                    'attempt' => $attempt,
                ]);
                if ($attempt === $attempts) {
                    throw $e;
                }
            }

            sleep(2);
        }

        throw $lastError ?? new RuntimeException('OpenAI request failed.');
    }
}
