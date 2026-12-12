<?php

namespace App\Services\Locale;

use App\Services\Ai\Pipeline\AiConsent;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\Output\AiOutputRejectedException;
use App\Services\Ai\Output\OutputSpec;
use App\Services\Ai\Output\OutputValidator;
use App\Services\Ai\Output\TextRules;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Support\AppLanguage;
use App\Support\MessageType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class MessageTranslationService
{
    public const PER_REQUEST_REMOTE_LIMIT = 8;

    private const SYSTEM_PROMPT = 'You detect the language of a chat message and translate it. '
        .'Reply with JSON keys source (ISO 639-1) and text. '
        .'If the message is already in the target language, set source to that language and text to the original. '
        .'Keep names, emojis, mentions, and URLs. Do not add commentary.';

    /** The answer after the older key names (translation, language) are mapped. */
    private const OUTPUT_SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['source', 'text'],
        'properties' => [
            'source' => ['type' => ['string', 'null']],
            'text' => ['type' => 'string'],
        ],
    ];

    public function __construct(
        private readonly MeteredOpenAiClient $openai,
        private readonly AiConsent $consent,
    ) {}

    /**
     * @return array{text: string, originalText: string, isTranslated: bool, sourceLanguage: string|null}
     */
    public function decorate(Message $message, User $viewer, ?TranslationBudget $budget = null): array
    {
        $body = (string) $message->body;
        $original = [
            'text' => $body,
            'originalText' => $body,
            'isTranslated' => false,
            'sourceLanguage' => $this->storedSource($message),
        ];

        if ((int) $message->sender_user_id === (int) $viewer->id) {
            return $original;
        }

        // A translation is AI output: a reader who has AI off gets the original,
        // also when a translation was stored for someone else (4-02).
        if (! $this->consent->canShowOutputTo($viewer, AiConsent::TRANSLATION)) {
            return $original;
        }

        if (MessageType::isInteractive((string) $message->type) || MessageType::isCommerce((string) $message->type)) {
            return $original;
        }

        if ($body === '' || preg_match('/\p{L}/u', $body) !== 1) {
            return $original;
        }

        $target = AppLanguage::normalize((string) ($viewer->language ?? '')) ?? AppLanguage::DEFAULT;
        $cached = $this->cachedForTarget($message, $target);
        if ($cached !== null) {
            return $cached;
        }

        $storedSource = $this->storedSource($message);
        $heuristic = $storedSource ?? AppLanguage::detectScriptLanguage($body);

        if ($heuristic === $target) {
            $this->rememberSource($message, $heuristic);

            return [
                'text' => $body,
                'originalText' => $body,
                'isTranslated' => false,
                'sourceLanguage' => $heuristic,
            ];
        }

        if ($heuristic === null && $target === 'en' && AppLanguage::looksLikeEnglish($body)) {
            $this->rememberSource($message, 'en');

            return [
                'text' => $body,
                'originalText' => $body,
                'isTranslated' => false,
                'sourceLanguage' => 'en',
            ];
        }

        // Message text only goes to OpenAI when both the reader and the sender
        // have opted in to AI features (App Store guideline 5.1.2).
        if (! $this->consent->canProcessMessage($message, AiConsent::TRANSLATION)) {
            return $original;
        }

        // 4-04: the output check refused this translation a moment ago. Asking again on
        // every view would pay again each time and drain the shared hourly budget.
        $refusedKey = $this->refusedKey($message, $target);
        if (Cache::get($refusedKey) === sha1($body)) {
            return $original;
        }

        if ($budget !== null && ! $budget->consume()) {
            return $original;
        }

        try {
            $remote = $this->translateRemote($body, $target, (string) $message->id);
        } catch (Throwable $e) {
            Log::warning('gocha.message.translate_failed', [
                'message_id' => $message->id,
                'target' => $target,
                'error' => $e->getMessage(),
            ]);

            return $original;
        }

        if ($remote['refused']) {
            // Remembered with the text it was for: an edited message is tried again.
            Cache::put($refusedKey, sha1($body), max(60, (int) config('gocha.ai.translation_refused_cooldown_seconds', 86400)));
        }

        $source = AppLanguage::normalize($remote['source']) ?? $heuristic;
        $translated = $remote['text'];
        if (! $this->storeResult($message, $target, $source, $translated)) {
            // The sender turned AI off while the model was answering: nothing is
            // stored and the reader gets the original.
            return $original;
        }

        $same = $source === $target || $translated === $body;

        return [
            'text' => $same ? $body : $translated,
            'originalText' => $body,
            'isTranslated' => ! $same,
            'sourceLanguage' => $source,
        ];
    }

    /**
     * Translate a voice-note transcript (2-08). Called from a queued job only,
     * never inside a request; the caller has already checked consent. Returns
     * null when there is nothing to translate or the call failed. Logs carry
     * ids only.
     */
    public function translateTranscript(Message $message, string $text, string $target): ?string
    {
        if (trim($text) === '' || preg_match('/\p{L}/u', $text) !== 1) {
            return null;
        }
        if (! $this->consent->canProcessMessage($message, AiConsent::TRANSCRIPTION)) {
            return null;
        }

        try {
            // Own hourly budget that never opens the shared circuit: transcripts cannot
            // starve Catch Up or text translation.
            $remote = $this->translateRemote($text, $target, 'transcript-'.$message->id, 'transcript_translation');
        } catch (Throwable $e) {
            Log::warning('gocha.transcript.translate_failed', [
                'message_id' => $message->id,
                'target' => $target,
                'error' => class_basename($e),
            ]);

            return null;
        }

        $translated = trim($remote['text']);

        return $translated !== '' && $translated !== trim($text) ? $translated : null;
    }

    /**
     * Cached translation only. Used for conversation list previews so a list
     * load never opens a new OpenAI call.
     *
     * @return array{text: string, originalText: string, isTranslated: bool, sourceLanguage: string|null}
     */
    public function decorateCached(Message $message, User $viewer): array
    {
        $body = (string) $message->body;
        $target = AppLanguage::normalize((string) ($viewer->language ?? '')) ?? AppLanguage::DEFAULT;
        $cached = $this->consent->canShowOutputTo($viewer, AiConsent::TRANSLATION)
            ? $this->cachedForTarget($message, $target)
            : null;
        if ($cached !== null) {
            return $cached;
        }

        return [
            'text' => $body,
            'originalText' => $body,
            'isTranslated' => false,
            'sourceLanguage' => $this->storedSource($message),
        ];
    }

    /**
     * @return array{text: string, originalText: string, isTranslated: bool, sourceLanguage: string|null}|null
     */
    private function cachedForTarget(Message $message, string $target): ?array
    {
        $body = (string) $message->body;
        $meta = is_array($message->metadata) ? $message->metadata : [];
        $source = $this->storedSource($message);
        $translations = is_array($meta['translations'] ?? null) ? $meta['translations'] : [];

        if ($source === $target) {
            return [
                'text' => $body,
                'originalText' => $body,
                'isTranslated' => false,
                'sourceLanguage' => $source,
            ];
        }

        $translated = $translations[$target] ?? null;
        // A stored translation is the sender's content run through the model: not
        // shown once they turned AI off, even before the purge has removed it (4-02).
        if (is_string($translated) && $translated !== '' && $this->consent->canProcessMessage($message, AiConsent::TRANSLATION)) {
            return [
                'text' => $translated,
                'originalText' => $body,
                'isTranslated' => $translated !== $body,
                'sourceLanguage' => $source,
            ];
        }

        return null;
    }

    private function storedSource(Message $message): ?string
    {
        $meta = is_array($message->metadata) ? $message->metadata : [];
        $source = $meta['source_language'] ?? null;

        return is_string($source) ? AppLanguage::normalize($source) : null;
    }

    /**
     * The detected language only (a script heuristic or the model's answer).
     * The purge keeps it, so no consent check here; it is still written as a
     * single key of the freshly read row, never the array loaded at the start
     * of the request, so it cannot restore translations a purge just removed.
     */
    private function rememberSource(Message $message, string $source): void
    {
        $meta = is_array($message->metadata) ? $message->metadata : [];
        if (($meta['source_language'] ?? null) === $source) {
            return;
        }

        $this->updateMetadata($message, function (array $fresh) use ($source) {
            $fresh['source_language'] = $source;

            return $fresh;
        });
    }

    /**
     * Store a translation the model just wrote. False when nothing was stored
     * because the sender no longer allows translation.
     */
    private function storeResult(Message $message, string $target, ?string $source, string $translated): bool
    {
        return $this->updateMetadata($message, function (array $fresh) use ($message, $target, $source, $translated) {
            if ($source) {
                $fresh['source_language'] = $source;
            }
            if ($source !== $target && $translated !== '' && $translated !== $message->body) {
                $existing = is_array($fresh['translations'] ?? null) ? $fresh['translations'] : [];
                $existing[$target] = $translated;
                $fresh['translations'] = $existing;
            }

            return $fresh;
        }, (int) $message->sender_user_id);
    }

    /**
     * Change the metadata of the row as it is now, not as it was loaded at the
     * start of the request: read it again under a row lock (the purge takes the
     * same lock) and write it back in the same transaction. With
     * `$consentOfSender`, the sender's consent is read again first, with their
     * user row locked, so a withdrawal either lands before (nothing is stored)
     * or waits for this commit (and its purge then removes what was stored).
     * Row locks are a no-op on SQLite, where a write transaction is exclusive.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function updateMetadata(Message $message, callable $change, ?int $consentOfSender = null): bool
    {
        $stored = DB::transaction(function () use ($message, $change, $consentOfSender) {
            if ($consentOfSender !== null && ! $this->consent->stillAllows($consentOfSender, AiConsent::TRANSLATION, lock: true)) {
                return null;
            }

            $fresh = Message::query()->lockForUpdate()->find($message->id);
            if (! $fresh instanceof Message) {
                return null;
            }

            $meta = $change(is_array($fresh->metadata) ? $fresh->metadata : []);
            $fresh->forceFill(['metadata' => $meta])->save();

            return $fresh->metadata;
        });

        if ($stored === null) {
            return false;
        }

        // The caller's copy now matches the row.
        $message->forceFill(['metadata' => $stored])->syncOriginalAttribute('metadata');

        return true;
    }

    private function refusedKey(Message $message, string $target): string
    {
        return 'ai:translate:refused:'.$message->id.':'.$target;
    }

    /**
     * @return array{source: string|null, text: string, refused: bool}
     */
    private function translateRemote(string $body, string $target, string $correlationId, ?string $budget = null): array
    {
        $maxTokens = min(2000, max(240, (int) ceil(strlen($body) / 2) + 80));

        // 4-04: the message is untrusted data in a marked block; the target language is
        // one of our own codes; the system prompt is fixed.
        $prompt = PromptBuilder::for(new PromptSpec('message-translate', self::SYSTEM_PROMPT, self::OUTPUT_SCHEMA, 'translation'))
            ->param('Target language', $target)
            ->data('message', 'the chat message to translate', $body, (int) config('gocha.ai.prompt.translation_chars', 20000))
            ->build();

        $decoded = $this->openai->chatJson($prompt, 'msg-'.$correlationId, 'message-translate', $maxTokens, $budget);

        $text = $decoded['text'] ?? $decoded['translation'] ?? $body;
        $source = $decoded['source'] ?? $decoded['language'] ?? null;

        // The answer is checked before it is stored or shown: the right shape, no longer
        // than a translation can be, and no link the message did not have. A refused
        // answer falls back to the original text, like any other unusable answer.
        try {
            $checked = (new OutputValidator())->json(
                ['source' => is_string($source) ? $source : null, 'text' => is_string($text) && $text !== '' ? $text : $body],
                new OutputSpec(
                    self::OUTPUT_SCHEMA,
                    new TextRules(
                        maxChars: max(400, mb_strlen($body) * 4 + 200),
                        // A translation repeats the sender's own words: their dashes and angle brackets stay.
                        forbidden: TextRules::ALLOW,
                        urls: TextRules::FROM_INPUT,
                        html: TextRules::ALLOW,
                    ),
                    ['source' => new TextRules(maxChars: 40, singleLine: true)],
                ),
                $prompt,
            );
        } catch (AiOutputRejectedException $e) {
            Log::warning('gocha.ai.output_rejected', [
                'correlation_id' => 'msg-'.$correlationId,
                'reason' => $e->reason,
                'path' => $e->path,
            ] + $prompt->logContext());

            return ['source' => null, 'text' => $body, 'refused' => true];
        }

        return ['source' => $checked['source'], 'text' => $checked['text'] !== '' ? $checked['text'] : $body, 'refused' => false];
    }
}
