<?php

namespace App\Services\Ai;

use App\Services\Alerts\SuperAdminAlerter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MeteredOpenAiClient
{
    public function __construct(private SuperAdminAlerter $alerts)
    {
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  string|null  $budget  null = the shared chat budget (opens the circuit when spent);
     *                               'transcript_translation' = its own hourly budget (2-08) that never opens it
     * @return array<string, mixed>
     */
    public function chatJson(array $messages, string $correlationId, string $step, ?int $maxTokens = null, ?string $budget = null): array
    {
        $content = $this->chatCompletion($messages, $correlationId, $step, $maxTokens, true, $budget);
        $decoded = json_decode($content, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('OpenAI returned non-JSON content.');
        }

        return $decoded;
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     */
    public function chatText(array $messages, string $correlationId, string $step, ?int $maxTokens = null): string
    {
        return $this->chatCompletion($messages, $correlationId, $step, $maxTokens, false);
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
     * @param  array<int, array{role: string, content: string|array<int, array<string, mixed>>}>  $messages
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function structuredJson(array $messages, array $schema, string $schemaName, string $model, string $correlationId, string $step): array
    {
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
     * @param  \Closure(): Response  $send
     */
    private function postWithRetry(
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
                    throw new RuntimeException('OpenAI rejected the API key.');
                }

                if (! in_array($status, [408, 429, 502, 503, 504], true) || $attempt === $attempts) {
                    throw new RuntimeException('OpenAI HTTP '.$status);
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
