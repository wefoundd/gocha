<?php

namespace App\Services\Chat;

use App\Services\Ai\Pipeline\AiConsent;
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
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        private readonly AiConsent $consent,
        private readonly MessageTranslationService $translations,
        private readonly PrivateMedia $media,
        private readonly VoiceTranscoder $transcoder,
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
            || ! $this->consent->canProcessContentOf($sender, AiConsent::TRANSCRIPTION)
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
     * Run by TranscribeVoiceMessage. Returns the message (with its transcript
     * row set, so payloads need no query) when the transcript changed and the
     * job should announce it; null when there is nothing to say.
     */
    public function transcribe(int $messageId): ?Message
    {
        // Claim: only one worker moves pending -> processing and may call OpenAI.
        $claimed = MessageTranscript::query()
            ->where('message_id', $messageId)
            ->where('status', MessageTranscript::PENDING)
            ->update(['status' => MessageTranscript::PROCESSING, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return null;
        }
        $row = MessageTranscript::query()->where('message_id', $messageId)->first();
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
            ! $sender instanceof User || ! $this->consent->canProcessContentOf($sender, AiConsent::TRANSCRIPTION) => 'consent',
            default => null,
        };
        if ($reason !== null) {
            return $this->finish($row, $message, MessageTranscript::UNAVAILABLE, $reason);
        }

        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $path = is_string($metadata['mediaPath'] ?? null) ? $metadata['mediaPath'] : '';
        // The private disk (or the legacy public copy), never a public URL.
        $local = $path !== '' && PrivateMedia::isChatPath($path) ? $this->media->resolve($path) : null;
        if ($local === null) {
            return $this->finish($row, $message, MessageTranscript::FAILED, 'no_audio');
        }
        $bytes = (int) @filesize($local);
        if ($bytes > (int) config('gocha.transcription.max_bytes')) {
            return $this->finish($row, $message, MessageTranscript::FAILED, 'too_large');
        }

        if (! $this->reserveDailyAllowance((int) $sender->id, $this->measuredSeconds($local, $bytes, $metadata))) {
            return $this->finish($row, $message, MessageTranscript::UNAVAILABLE, 'daily_cap');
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

        if ($result['text'] === '') {
            return $this->finish($row, $message, MessageTranscript::FAILED, 'empty');
        }
        // Asked again: the sender may have turned AI off while the note was being transcribed.
        if (! $this->consent->stillAllows((int) $sender->id, AiConsent::TRANSCRIPTION)) {
            return $this->finish($row, $message, MessageTranscript::UNAVAILABLE, 'consent');
        }

        $language = self::languageCode($result['language']);
        $done = $this->finish($row, $message, MessageTranscript::DONE, null, [
            'text' => $result['text'],
            'language' => $language,
            'translations' => null,
        ]);

        // Unknown language: nothing to compare with, so no translation fan-out.
        // One small job per language, so each stays inside the queue timeout.
        if ($done !== null && $language !== null) {
            foreach ($this->audienceLanguages($message, $language) as $target) {
                TranslateVoiceTranscript::dispatch((int) $message->id, $target);
            }
        }

        return $done;
    }

    /**
     * Run by TranslateVoiceTranscript: adds one translation to a finished
     * transcript. Returns the message when one was added.
     */
    public function translate(int $messageId, string $language): ?Message
    {
        if (! $this->enabled()) {
            return null;
        }

        $row = MessageTranscript::query()
            ->where('message_id', $messageId)
            ->where('status', MessageTranscript::DONE)
            ->first();
        $message = $row ? Message::query()->with('sender')->find($messageId) : null;
        if (! $row || ! $message || $message->deleted_at !== null || ! $this->consent->canProcessMessage($message, AiConsent::TRANSCRIPTION)) {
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

        // Locked re-read: another language's job, a delete or a consent purge may have run meanwhile.
        $fresh = DB::transaction(function () use ($row, $language, $translated) {
            $fresh = MessageTranscript::query()->whereKey($row->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->status !== MessageTranscript::DONE) {
                return null;
            }
            $all = is_array($fresh->translations) ? $fresh->translations : [];
            $all[$language] = $translated;
            $fresh->forceFill(['translations' => $all])->save();

            return $fresh;
        });
        if (! $fresh) {
            return null;
        }

        return $message->setRelation('transcript', $fresh);
    }

    /** Called by the job's failed() hook: no transcript, ids only. */
    public function markFailed(int $messageId): void
    {
        MessageTranscript::query()
            ->where('message_id', $messageId)
            ->whereIn('status', [MessageTranscript::PENDING, MessageTranscript::PROCESSING])
            ->update(['status' => MessageTranscript::FAILED, 'reason' => 'job']);
    }

    /**
     * The sender turned AI processing off: wipe the transcripts of their notes
     * (text and translations gone, status unavailable). Returns the ids of the
     * messages that changed, for the caller to announce. Run by the
     * PurgeSenderTranscripts job. With `$before` (the withdrawal time), only
     * transcripts queued up to then: one made after they turned AI back on stays.
     *
     * @return list<int>
     */
    public function purgeForSender(int $userId, ?CarbonInterface $before = null): array
    {
        $ids = MessageTranscript::query()
            ->whereIn('message_id', Message::query()->select('id')->where('sender_user_id', $userId))
            ->when($before !== null, fn ($query) => $query->where('created_at', '<=', $before))
            ->where(fn ($query) => $query->where('status', '!=', MessageTranscript::UNAVAILABLE)
                ->orWhereNotNull('text')
                ->orWhereNotNull('translations'))
            ->pluck('message_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            MessageTranscript::query()->whereIn('message_id', $chunk)->update([
                'status' => MessageTranscript::UNAVAILABLE,
                'reason' => 'consent',
                'text' => null,
                'translations' => null,
                'language' => null,
                'updated_at' => now(),
            ]);
        }

        if ($ids !== []) {
            Log::info('gocha.transcription.purged', ['user_id' => $userId, 'count' => count($ids)]);
        }

        return $ids;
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
        if (
            ! $this->consent->canShowOutputTo($viewer, AiConsent::TRANSCRIPTION)
            || ! $sender instanceof User
            || ! $this->consent->canProcessContentOf($sender, AiConsent::TRANSCRIPTION)
        ) {
            return ['status' => MessageTranscript::UNAVAILABLE] + $empty;
        }

        if ($row->status !== MessageTranscript::DONE) {
            // `processing` is internal; clients see it as pending.
            return $row->status === MessageTranscript::PROCESSING ? ['status' => MessageTranscript::PENDING] + $empty : $empty;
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

    /**
     * Ends a claimed row. Written only while it is still `processing`, under a
     * row lock: a note deleted meanwhile stays deleted (no insert), and a
     * consent purge that ran meanwhile is not overwritten with text.
     *
     * @param  array<string, mixed>  $fields
     */
    private function finish(MessageTranscript $row, Message $message, string $status, ?string $reason, array $fields = []): ?Message
    {
        $saved = DB::transaction(function () use ($row, $status, $reason, $fields) {
            $fresh = MessageTranscript::query()->whereKey($row->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->status !== MessageTranscript::PROCESSING) {
                return null;
            }
            $fresh->forceFill([...$fields, 'status' => $status, 'reason' => $reason])->save();

            return $fresh;
        });

        Log::info('gocha.transcription.finished', [
            'message_id' => $message->id,
            'status' => $saved ? $status : 'superseded',
            'reason' => $reason,
        ]);

        return $saved ? $message->setRelation('transcript', $saved) : null;
    }

    /**
     * Seconds to count against the sender's daily cap: measured by ffprobe,
     * else estimated from the file size; never less than the client's claim.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function measuredSeconds(string $local, int $bytes, array $metadata): int
    {
        $measured = $this->transcoder->durationSeconds($local);
        $estimate = $measured ?? $bytes / max(1, (int) config('gocha.transcription.estimate_bytes_per_second', 4000));
        $claimed = is_numeric($metadata['durationSec'] ?? null) ? (int) $metadata['durationSec'] : 0;

        return max(1, (int) ceil($estimate), $claimed);
    }

    /**
     * Reserve before the call: increment first, then compare, so parallel
     * workers cannot both pass the last slot. A refused note gives its share back.
     */
    private function reserveDailyAllowance(int $userId, int $seconds): bool
    {
        $day = now()->format('Ymd');
        $secondsKey = 'gocha:transcribe:seconds:'.$userId.':'.$day;
        $notesKey = 'gocha:transcribe:notes:'.$userId.':'.$day;
        Cache::add($secondsKey, 0, now()->endOfDay());
        Cache::add($notesKey, 0, now()->endOfDay());

        $usedSeconds = (int) Cache::increment($secondsKey, $seconds);
        $usedNotes = (int) Cache::increment($notesKey);
        if (
            $usedSeconds <= (int) config('gocha.transcription.daily_seconds_per_user', 3600)
            && $usedNotes <= (int) config('gocha.transcription.daily_notes_per_user', 200)
        ) {
            return true;
        }

        Cache::decrement($secondsKey, $seconds);
        Cache::decrement($notesKey);

        return false;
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
                || ! $this->consent->canShowOutputTo($user, AiConsent::TRANSCRIPTION))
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
