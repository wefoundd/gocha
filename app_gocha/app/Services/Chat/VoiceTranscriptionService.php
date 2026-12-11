<?php

namespace App\Services\Chat;

use App\Jobs\Chat\TranscribeVoiceMessage;
use App\Jobs\Chat\TranslateVoiceTranscript;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTranscript;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiBudgetExceededException;
use App\Services\Ai\OpenAiCircuitOpenException;
use App\Services\Locale\MessageTranslationService;
use App\Services\Media\PrivateMedia;
use App\Support\AppLanguage;
use App\Support\MessageType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Voice-note transcription (2-08, docs/design/transcription.md).
 *
 * Rules:
 * - Only when GOCHA_TRANSCRIPTION_ENABLED is on, on a real queue, and the
 *   sender allows AI processing. Broadcast lists are not transcribed.
 * - A viewer sees the text only while both the viewer and the sender allow
 *   AI processing; otherwise the payload says `unavailable`.
 * - OpenAI is called from queued jobs only, never inside a request.
 * - Logs and job payloads carry ids and short codes, never audio or text.
 */
class VoiceTranscriptionService
{
    public function __construct(
        private readonly MeteredOpenAiClient $openai,
        private readonly MessageTranslationService $translations,
        private readonly PrivateMedia $media,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('gocha.transcription.enabled');
    }

    /**
     * After a voice note is stored: mark it pending and queue the job. Never
     * fails the send.
     */
    public function queue(Conversation $conversation, Message $message, User $sender): void
    {
        if (
            ! $this->enabled()
            || (string) $message->type !== MessageType::VOICE
            || $conversation->isBroadcast()
            || ! $sender->allowsAiProcessing()
        ) {
            return;
        }

        try {
            if ($this->queueRunsInRequest()) {
                // Same gate as push: a sync queue would call OpenAI inside the request.
                if (Cache::add('gocha.transcription.sync_queue_warned', 1, 3600)) {
                    Log::warning('gocha.transcription.skipped_sync_queue');
                }

                return;
            }

            MessageTranscript::query()->firstOrCreate(
                ['message_id' => $message->id],
                ['status' => MessageTranscript::PENDING],
            );
            TranscribeVoiceMessage::dispatch((int) $message->id)->afterCommit();
        } catch (Throwable $e) {
            if (app()->runningUnitTests()) {
                throw $e;
            }
            report($e);
        }
    }

    /**
     * Run by TranscribeVoiceMessage. Returns the message when its transcript
     * changed (so the job announces it), null when there is nothing to say.
     */
    public function transcribe(int $messageId): ?Message
    {
        $row = MessageTranscript::query()
            ->where('message_id', $messageId)
            ->where('status', MessageTranscript::PENDING)
            ->first();
        if (! $row) {
            return null;
        }

        $message = Message::query()->with(['sender', 'conversation'])->find($messageId);
        if (! $message || $message->deleted_at !== null) {
            $row->delete();

            return null;
        }

        $sender = $message->sender;
        $reason = match (true) {
            ! $this->enabled() => 'disabled',
            ! $sender instanceof User || ! $sender->allowsAiProcessing() => 'consent',
            default => null,
        };
        if ($reason !== null) {
            return $this->finish($row, $message, MessageTranscript::UNAVAILABLE, $reason);
        }

        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $seconds = max(1, (int) ($metadata['durationSec'] ?? 1));
        $dayKey = 'gocha:transcribe:seconds:'.$sender->id.':'.now()->format('Ymd');
        $cap = (int) config('gocha.transcription.daily_seconds_per_user', 3600);
        if ((int) Cache::get($dayKey, 0) + $seconds > $cap) {
            return $this->finish($row, $message, MessageTranscript::UNAVAILABLE, 'daily_cap');
        }

        $path = is_string($metadata['mediaPath'] ?? null) ? $metadata['mediaPath'] : '';
        // The private disk (or the legacy public copy), never a public URL.
        $local = $path !== '' && PrivateMedia::isChatPath($path) ? $this->media->resolve($path) : null;
        if ($local === null) {
            return $this->finish($row, $message, MessageTranscript::FAILED, 'no_audio');
        }
        if ((int) @filesize($local) > (int) config('gocha.transcription.max_bytes')) {
            return $this->finish($row, $message, MessageTranscript::FAILED, 'too_large');
        }

        try {
            $result = $this->openai->transcribe($local, basename($path), 'voice-'.$message->id);
        } catch (OpenAiBudgetExceededException|OpenAiCircuitOpenException) {
            return $this->finish($row, $message, MessageTranscript::UNAVAILABLE, 'budget');
        } catch (Throwable $e) {
            Log::warning('gocha.transcription.failed', [
                'message_id' => $message->id,
                'error' => class_basename($e),
            ]);

            return $this->finish($row, $message, MessageTranscript::FAILED, 'error');
        }

        Cache::add($dayKey, 0, now()->endOfDay());
        Cache::increment($dayKey, $seconds);

        if ($result['text'] === '') {
            return $this->finish($row, $message, MessageTranscript::FAILED, 'empty');
        }

        $row->fill([
            'text' => $result['text'],
            'language' => self::languageCode($result['language']),
            'translations' => null,
        ]);
        $done = $this->finish($row, $message, MessageTranscript::DONE, null);

        // One small job per language, so each stays inside the queue timeout.
        foreach ($this->audienceLanguages($message, $row->language) as $language) {
            TranslateVoiceTranscript::dispatch((int) $message->id, $language);
        }

        return $done;
    }

    /**
     * Run by TranslateVoiceTranscript: adds one translation to a finished
     * transcript. Returns the message when one was added.
     */
    public function translate(int $messageId, string $language): ?Message
    {
        $row = MessageTranscript::query()
            ->where('message_id', $messageId)
            ->where('status', MessageTranscript::DONE)
            ->first();
        $message = $row ? Message::query()->with('sender')->find($messageId) : null;
        if (! $row || ! $message || $message->deleted_at !== null || ! $message->sender?->allowsAiProcessing()) {
            return null;
        }

        $existing = is_array($row->translations) ? $row->translations : [];
        if (isset($existing[$language])) {
            return null;
        }

        $translated = $this->translations->translateTranscript($message, (string) $row->text, $language);
        if ($translated === null) {
            return null;
        }

        // Read again: another language's job may have written meanwhile.
        $fresh = MessageTranscript::query()->whereKey($row->id)->first();
        if (! $fresh) {
            return null;
        }
        $all = is_array($fresh->translations) ? $fresh->translations : [];
        $all[$language] = $translated;
        $fresh->forceFill(['translations' => $all])->save();

        return $message;
    }

    /** Called by the job's failed() hook: no transcript, ids only. */
    public function markFailed(int $messageId): void
    {
        MessageTranscript::query()
            ->where('message_id', $messageId)
            ->where('status', MessageTranscript::PENDING)
            ->update(['status' => MessageTranscript::FAILED, 'reason' => 'job']);
    }

    /**
     * The `transcript` field of a voice message for one viewer, or null when
     * the note was never queued. Reads stored data only: never calls OpenAI.
     *
     * @return array{status: string, text: string|null, originalText: string|null, isTranslated: bool, language: string|null}|null
     */
    public function payload(Message $message, User $viewer): ?array
    {
        if ((string) $message->type !== MessageType::VOICE) {
            return null;
        }

        $row = $message->relationLoaded('transcript') ? $message->transcript : $message->transcript()->first();
        if (! $row instanceof MessageTranscript) {
            return null;
        }

        $empty = ['status' => $row->status, 'text' => null, 'originalText' => null, 'isTranslated' => false, 'language' => null];

        $sender = $message->relationLoaded('sender') ? $message->sender : $message->sender()->first();
        if (! $viewer->allowsAiProcessing() || ! $sender instanceof User || ! $sender->allowsAiProcessing()) {
            return ['status' => MessageTranscript::UNAVAILABLE] + $empty;
        }

        if ($row->status !== MessageTranscript::DONE) {
            return $empty;
        }

        $original = (string) $row->text;
        $text = $original;
        if ((int) $viewer->id !== (int) $message->sender_user_id) {
            $target = AppLanguage::normalize((string) ($viewer->language ?? '')) ?? AppLanguage::DEFAULT;
            $translations = is_array($row->translations) ? $row->translations : [];
            if ($target !== $row->language && is_string($translations[$target] ?? null)) {
                $text = $translations[$target];
            }
        }

        return [
            'status' => MessageTranscript::DONE,
            'text' => $text,
            'originalText' => $original,
            'isTranslated' => $text !== $original,
            'language' => $row->language,
        ];
    }

    private function finish(MessageTranscript $row, Message $message, string $status, ?string $reason): Message
    {
        // An update, never an insert: a note deleted meanwhile stays deleted.
        $row->forceFill(['status' => $status, 'reason' => $reason])->save();

        Log::info('gocha.transcription.finished', [
            'message_id' => $message->id,
            'status' => $status,
            'reason' => $reason,
        ]);

        return $message;
    }

    /**
     * App languages of the members who will see the transcript and differ from
     * its language. Bounded by config.
     *
     * @return list<string>
     */
    private function audienceLanguages(Message $message, ?string $language): array
    {
        $conversation = $message->conversation;
        if (! $conversation instanceof Conversation) {
            return [];
        }

        $hidden = UserBlock::hiddenUserIdsFor((int) $message->sender_user_id);
        $languages = $conversation->participants()->get()
            ->reject(fn (User $user) => (int) $user->id === (int) $message->sender_user_id
                || in_array((int) $user->id, $hidden, true)
                || ! $user->allowsAiProcessing())
            ->map(fn (User $user) => AppLanguage::normalize((string) ($user->language ?? '')) ?? AppLanguage::DEFAULT)
            ->reject(fn (string $code) => $code === $language)
            ->unique()
            ->values()
            ->all();

        return array_slice($languages, 0, (int) config('gocha.transcription.max_translation_languages', 4));
    }

    private static function languageCode(?string $language): ?string
    {
        if ($language === null || trim($language) === '') {
            return null;
        }
        $base = strtolower(explode('-', str_replace('_', '-', trim($language)))[0]);

        return AppLanguage::normalize($base) ?? (preg_match('/^[a-z]{2,3}$/', $base) === 1 ? $base : null);
    }

    private function queueRunsInRequest(): bool
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');

        return $driver === 'sync' && ! app()->environment('local', 'testing');
    }
}
