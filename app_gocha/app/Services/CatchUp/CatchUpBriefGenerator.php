<?php

namespace App\Services\CatchUp;

use App\Models\CatchUpBrief;
use App\Models\CatchUpOverview;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\MessageTranscript;
use App\Models\PipelineHeartbeat;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiBudgetExceededException;
use App\Services\Ai\OpenAiCircuitOpenException;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\Ai\Pipeline\AiReservation;
use App\Services\Ai\Prompt\BuiltPrompt;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Services\CatchUp\Attention\AttentionContext;
use App\Services\CatchUp\Attention\AttentionSignal;
use App\Services\Alerts\SuperAdminAlerter;
use App\Support\ConversationType;
use App\Support\MessagePreview;
use App\Support\MessageType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CatchUpBriefGenerator
{
    /** A brief was written (one paid call). */
    public const WRITTEN = 'written';

    /** Nothing to do: no consent, no messages, or the brief is already current. */
    public const SKIPPED = 'skipped';

    /** The brief is stale but was refreshed a moment ago (pipeline only). */
    public const TOO_SOON = 'too_soon';

    public function __construct(
        private MeteredOpenAiClient $openAi,
        private CatchUpBriefValidator $validator,
        private SuperAdminAlerter $alerts,
        private AiGate $gate,
        private AiConsent $consent,
    ) {
    }

    /**
     * Refresh one person's brief of one conversation. Used by the AI pipeline
     * (docs/design/ai-pipeline.md) right after new messages; the sweep below
     * does the same for everyone every five minutes.
     *
     * @param  int  $minRefreshSeconds  leave a brief younger than this alone (0 = always refresh)
     * @return self::WRITTEN|self::SKIPPED|self::TOO_SOON
     *
     * @throws AiRefusedException when the pipeline's gate refuses the call
     */
    public function refreshParticipant(ConversationParticipant $participant, string $correlationId, int $minRefreshSeconds = 0): string
    {
        return $this->refresh($participant, $correlationId, $minRefreshSeconds);
    }

    public function generate(string $correlationId): int
    {
        $lockDomain = (string) config('gocha.catch_up.lock_domain', 'catch-up-generate');
        $lockSeconds = (int) config('gocha.catch_up.lock_seconds', 240);
        $lock = Cache::lock($lockDomain, $lockSeconds);

        if (! $lock->get()) {
            Log::info('skipped_lock_held', [
                'lock_domain' => $lockDomain,
                'job' => 'gocha:catch-up-generate',
                'correlation_id' => $correlationId,
            ]);
            $this->recordSkip($lockDomain);
            return 0;
        }

        $started = microtime(true);
        $written = 0;
        $failures = 0;

        try {
            // Only chats the participant may open (Conversation::allowsParticipant): a
            // broadcast list is its owner's alone, its recipients get no brief of it.
            $participants = ConversationParticipant::query()
                ->whereHas('conversation', fn ($query) => $query
                    ->whereNotNull('last_message_at')
                    ->where(fn ($access) => $access
                        ->where('conversations.type', '!=', ConversationType::BROADCAST)
                        ->orWhereColumn('conversations.created_by_user_id', 'conversation_participants.user_id')))
                ->orderBy('id')
                ->get();

            $maxRun = (int) config('gocha.catch_up.max_run_seconds', 240);
            $maxCalls = (int) config('gocha.catch_up.max_calls_per_run', 40);
            $calls = 0;

            foreach ($participants as $participant) {
                if ((microtime(true) - $started) >= ($maxRun - 20)) {
                    Log::warning('gocha.catch_up.time_cap', [
                        'correlation_id' => $correlationId,
                        'written' => $written,
                    ]);
                    break;
                }

                if ($calls >= $maxCalls) {
                    break;
                }

                try {
                    $didCall = $this->refreshBrief($participant, $correlationId);
                    if ($didCall) {
                        $calls++;
                        $written++;
                    }
                } catch (OpenAiCircuitOpenException|OpenAiBudgetExceededException $e) {
                    Log::warning('gocha.catch_up.stopped', [
                        'correlation_id' => $correlationId,
                        'reason' => $e->getMessage(),
                    ]);
                    break;
                } catch (AiRefusedException $e) {
                    // Pipeline on: the gate refused. One person's own limit does not stop the others.
                    if (! $e->stopsEveryone()) {
                        continue;
                    }
                    Log::warning('gocha.catch_up.stopped', [
                        'correlation_id' => $correlationId,
                        'reason' => $e->reason,
                    ]);
                    break;
                } catch (Throwable $e) {
                    $failures++;
                    // Pipeline on: a failed attempt may have been paid for and the hourly
                    // call budget does not apply, so it counts toward the run's cap.
                    if ($this->gate->enabled()) {
                        $calls++;
                    }
                    Log::warning('gocha.catch_up.brief_failed', [
                        'correlation_id' => $correlationId,
                        'user_id' => $participant->user_id,
                        'conversation_id' => $participant->conversation_id,
                        'error' => $this->oneLine($e->getMessage()),
                    ]);
                }
            }

            $this->recordSuccess($lockDomain, $written, $correlationId);

            if ($failures > 0) {
                $this->alerts->send(
                    'catch-up',
                    'catch-up-generate',
                    $failures.' conversation brief(s) failed after retries in this run.',
                    '3 attempts, 2 seconds apart',
                    $correlationId,
                );
            }

            return $written;
        } finally {
            $lock->release();
        }
    }

    private function refreshBrief(ConversationParticipant $participant, string $correlationId): bool
    {
        return $this->refresh($participant, $correlationId, 0) === self::WRITTEN;
    }

    private function refresh(ConversationParticipant $participant, string $correlationId, int $minRefreshSeconds): string
    {
        $user = User::query()->find($participant->user_id);
        $conversation = Conversation::query()
            ->with('participants')
            ->find($participant->conversation_id);

        if (! $user || ! $conversation) {
            return self::SKIPPED;
        }

        // The one access rule (a broadcast list is only open to its owner): no
        // brief of a chat the reader cannot open, and none left from before.
        if (! $conversation->allowsParticipant($user)) {
            $this->forgetBrief((int) $user->id, (int) $conversation->id);

            return self::SKIPPED;
        }

        // Summaries send chat text to OpenAI, so they need the reader's opt-in
        // and only include messages from senders who opted in (guideline 5.1.2).
        // Both rules live in AiConsent.
        if (! $this->consent->canTrigger($user, AiConsent::CATCH_UP)) {
            return self::SKIPPED;
        }

        $limit = (int) config('gocha.catch_up.max_messages_per_conversation', 20);
        $messages = $this->consent->filterMessages(
            $this->visibleMessagesQuery((int) $conversation->id, $user)
                ->with(['sender', 'transcript'])
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->reverse(),
            AiConsent::CATCH_UP,
        );

        if ($messages->isEmpty()) {
            // Nothing left that may be summarized (for example the only other
            // sender turned AI off): an older brief would still show their words.
            $this->forgetBrief((int) $user->id, (int) $conversation->id);

            return self::SKIPPED;
        }

        /** @var Message $latest */
        $latest = $messages->last();
        $existing = CatchUpBrief::query()
            ->where('user_id', $user->id)
            ->where('conversation_id', $conversation->id)
            ->first();

        $entries = $this->transcriptEntries($messages, $user);
        $sourceHash = $this->sourceHash($entries);

        if ($existing && $this->isCurrent($existing, $sourceHash, $latest, $messages)) {
            return self::SKIPPED;
        }

        if ($minRefreshSeconds > 0 && $existing?->generated_at
            && $existing->generated_at->gt(now()->subSeconds($minRefreshSeconds))) {
            return self::TOO_SOON;
        }

        // Pipeline on: this brief failed for these very messages a moment ago. Trying
        // again before something new arrives would most likely fail and pay again.
        $failureKey = $this->failureKey((int) $user->id, (int) $conversation->id);
        if ($this->gate->enabled() && (int) Cache::get($failureKey, 0) === (int) $latest->id) {
            return self::SKIPPED;
        }

        // 4-06: the same call also names each item's signal, when the switch is on and
        // the reader and every other sender in the prompt agreed to the attention
        // feature (attentionContext). No extra call. The source hash
        // above does not know about it, so turning the switch on or off rewrites
        // nothing: signals come with the next brief a chat gets anyway.
        $attention = $this->attentionContext($messages, $user);

        try {
            // 4-04: the transcript is untrusted data in a marked block; the system prompt is fixed.
            // One entry per message: the viewer's own lines are marked by the builder (no
            // sender name can pose as them), and over the cap the oldest lines go first.
            $prompt = CatchUpBriefPrompt::build(
                PromptBuilder::for(new PromptSpec(CatchUpBriefPrompt::FEATURE, CatchUpBriefPrompt::system($attention !== null))),
                $entries,
                $attention !== null,
            );
            $decoded = $this->summarize($user, (int) $conversation->id, $prompt, $correlationId);

            // Items may only point at a message this prompt showed (4-05, the refs of 4-04).
            $validated = $this->validator->validate($decoded, $prompt, $attention);
        } catch (AiRefusedException|OpenAiCircuitOpenException|OpenAiBudgetExceededException $e) {
            // Refused before anything was tried: not this brief's fault.
            throw $e;
        } catch (Throwable $e) {
            if ($this->gate->enabled()) {
                Cache::put(
                    $failureKey,
                    (int) $latest->id,
                    max(60, (int) config('gocha.ai_pipeline.catch_up.failure_cooldown_seconds', 900)),
                );
            }

            throw $e;
        }

        // Asked again: the reader, or anyone whose messages are in the prompt, may
        // have turned AI off while the model was answering, and the purge has then
        // already run. Nothing is stored. Their user rows stay locked until the
        // brief is written, so a withdrawal saved meanwhile waits for it and its
        // purge then deletes it.
        // The reader is one of them.
        $people = $messages->pluck('sender_user_id')->push($user->id)->map(fn ($id) => (int) $id)->unique()->values()->all();
        $shownIds = array_values(array_filter(array_map(fn (string $ref) => $prompt->messageId($ref), $prompt->references)));
        $senderOf = $messages->mapWithKeys(fn (Message $message) => [(int) $message->id => (int) $message->sender_user_id])->all();
        $stored = DB::transaction(function () use ($user, $conversation, $people, &$validated, $latest, $shownIds, $sourceHash, $senderOf) {
            if (! $this->consent->stillAllowsContentOf($people, AiConsent::CATCH_UP, lock: true)) {
                return false;
            }

            // 4-06: a signal is kept only while the reader and the sender of its message
            // still allow the attention feature (same rows, already locked). Otherwise
            // the item is stored as the plain 4-05 item it also is.
            $validated['items'] = $this->withoutRefusedSignals($validated['items'], (int) $user->id, $senderOf);

            CatchUpBrief::query()->updateOrCreate(
                [
                    'user_id' => $user->id,
                    'conversation_id' => $conversation->id,
                ],
                [
                    'summary' => $validated['summary'],
                    'attention' => $validated['attention'],
                    'plans' => $validated['plans'],
                    'items' => $validated['items'],
                    'priority' => $validated['priority'],
                    'source_message_id' => $latest->id,
                    'source_message_ids' => $shownIds,
                    'source_hash' => $sourceHash,
                    'source_created_at' => $latest->created_at,
                    'generated_at' => now(),
                ],
            );

            return true;
        });

        if (! $stored) {
            Log::info('gocha.catch_up.brief_discarded', [
                'correlation_id' => $correlationId,
                'user_id' => $user->id,
                'conversation_id' => $conversation->id,
                'reason' => 'consent',
            ]);

            return self::SKIPPED;
        }

        Log::info('gocha.catch_up.brief_written', [
            'correlation_id' => $correlationId,
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'source_message_id' => $latest->id,
            'message_count' => $messages->count(),
            'priority' => $validated['priority'],
        ]);

        return self::WRITTEN;
    }

    /**
     * The one model call of a brief. Pipeline flag off: the shipped path
     * (hourly call budget of MeteredOpenAiClient). Flag on: through AiGate, so
     * consent, the circuit breaker, the money budgets and the ledger apply to
     * the sweep and to the event-driven jobs alike.
     *
     * @return array<string, mixed>
     */
    private function summarize(User $user, int $conversationId, BuiltPrompt $prompt, string $correlationId): array
    {
        if (! $this->gate->enabled()) {
            return $this->openAi->chatJson($prompt, $correlationId, 'catch-up-summarize', (int) config('gocha.catch_up.max_output_tokens', 600));
        }

        return $this->gate->run(
            AiFeature::CATCH_UP,
            $user,
            fn (AiReservation $reservation) => $this->openAi->chatJsonFor($reservation, $prompt, 'catch-up-summarize'),
            $conversationId,
            $correlationId,
            AiGate::promptBytes($prompt->messages),
        )->json;
    }

    /**
     * Messages the reader can see and may have summarized, whatever the
     * pipeline flag: never one deleted for everyone (the body is kept on the
     * row), never one the reader deleted for themselves, and never one from a
     * person blocked in either direction (the same rule as search and push).
     *
     * @return \Illuminate\Database\Eloquent\Builder<Message>
     */
    private function visibleMessagesQuery(int $conversationId, User $reader)
    {
        $hidden = UserBlock::hiddenUserIdsFor((int) $reader->id);

        return Message::query()
            ->where('conversation_id', $conversationId)
            ->whereNull('deleted_at')
            ->whereDoesntHave('hides', fn ($query) => $query->where('user_id', $reader->id))
            ->when($hidden !== [], fn ($query) => $query->whereNotIn('sender_user_id', $hidden));
    }

    /**
     * Whether the stored brief was written from exactly what the prompt would
     * hold now. A brief with a `source_hash` (PR #118 review): the same
     * messages with the same text, voice-note transcripts counted only where
     * this reader may see them and their sender allows it. A transcript row
     * that only got a translation, or a transcript this reader may not see,
     * changes nothing and costs nothing. A message that left the reader's view
     * (deleted, hidden, sender blocked or withdrawn) changes the set, so the
     * brief is written again without it. Older briefs keep the earlier rule.
     *
     * @param  \Illuminate\Support\Collection<int, Message>  $messages
     */
    private function isCurrent(CatchUpBrief $existing, string $sourceHash, Message $latest, $messages): bool
    {
        if ($existing->source_hash !== null) {
            return hash_equals((string) $existing->source_hash, $sourceHash);
        }

        return (int) $existing->source_message_id === (int) $latest->id
            && ! $this->transcriptArrivedSince($messages, $existing->generated_at);
    }

    /**
     * sha256 of the prompt's entries as they would be sent (reference and
     * text), without the sender names or the request's random markers.
     *
     * @param  list<array{ref: string, who: string, text: string, viewer: bool}>  $entries
     */
    private function sourceHash(array $entries): string
    {
        return hash('sha256', (string) json_encode(array_map(
            fn (array $entry) => [$entry['ref'], $entry['text']],
            $entries,
        )));
    }

    /**
     * Deletes the reader's brief of this chat, and their overall summary with
     * it: the overview repeats every brief it was written from (PR #118 review).
     */
    private function forgetBrief(int $userId, int $conversationId): void
    {
        $deleted = CatchUpBrief::query()
            ->where('user_id', $userId)
            ->where('conversation_id', $conversationId)
            ->delete();

        if ($deleted > 0) {
            CatchUpOverview::query()->where('user_id', $userId)->delete();
        }
    }

    /**
     * Older briefs only (no `source_hash`): a voice note of this prompt got its
     * transcript after the brief was written (4-05): the brief summarized
     * "[Voice message]" and is stale even though no new message arrived.
     *
     * @param  \Illuminate\Support\Collection<int, Message>  $messages
     */
    private function transcriptArrivedSince($messages, $generatedAt): bool
    {
        if ($generatedAt === null) {
            return true;
        }

        return $messages->contains(fn (Message $message) => $message->type === MessageType::VOICE
            && $message->transcript instanceof MessageTranscript
            && $message->transcript->status === MessageTranscript::DONE
            && $message->transcript->updated_at !== null
            && $message->transcript->updated_at->gt($generatedAt));
    }

    private function failureKey(int $userId, int $conversationId): string
    {
        return 'ai:catch_up:failed:'.$userId.':'.$conversationId;
    }

    /**
     * One entry per message for PromptBuilder::entries() (4-04), written as
     * `[m123] Name: text`. The builder records each `m<id>` reference; the
     * model cites one in `items[].messageId`, and the validator's shared check
     * drops any item whose reference the prompt did not show. The builder also
     * keeps every entry on one line and marks the viewer's own messages, so no
     * message or name can pose as another line or as the viewer.
     *
     * A voice note carries its transcript (2-08) when there is one and its
     * sender allows transcription (they are already filtered for Catch Up) and
     * the reader may see transcripts: the same rules as the chat itself.
     *
     * @param  \Illuminate\Support\Collection<int, Message>  $messages
     * @return list<array{ref: string, who: string, text: string, viewer: bool}>
     */
    private function transcriptEntries($messages, User $viewer): array
    {
        $showTranscripts = $this->consent->canShowOutputTo($viewer, AiConsent::TRANSCRIPTION);
        $maxTranscript = max(100, (int) config('gocha.catch_up.transcript_max_chars', 1500));
        $entries = [];
        foreach ($messages as $message) {
            $text = $this->oneLine((string) $message->body);

            $transcript = $showTranscripts && $message->type === MessageType::VOICE
                ? $this->transcriptText($message, $maxTranscript)
                : null;

            if ($transcript !== null) {
                $text = trim($text.' [voice note] '.$transcript);
            } elseif ($text === '') {
                $text = match ($message->type) {
                    // Named so the summary can say what was shared, not just "[file]".
                    MessageType::VOICE, MessageType::FILE => '['.MessagePreview::for($message).']',
                    default => '['.$message->type.']',
                };
            }
            $entries[] = [
                'ref' => PromptBuilder::messageReference((int) $message->id),
                'who' => (string) ($message->sender?->chatDisplayName() ?? 'Member'),
                'text' => $text,
                'viewer' => (int) $message->sender_user_id === (int) $viewer->id,
                // 4-06: written next to the ref (outside the text) only when detection is on.
                'day' => CatchUpBriefPrompt::day($message->created_at ?? now()),
            ];
        }

        return $entries;
    }

    /** The finished transcript of a voice note whose sender allows transcription, or null. */
    private function transcriptText(Message $message, int $max): ?string
    {
        $row = $message->transcript;
        if (! $row instanceof MessageTranscript || $row->status !== MessageTranscript::DONE) {
            return null;
        }
        if (! $this->consent->canProcessContentOf($message->sender, AiConsent::TRANSCRIPTION)) {
            return null;
        }

        $text = $this->oneLine((string) $row->text);
        if ($text === '') {
            return null;
        }

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max)).'...' : $text;
    }

    /**
     * 4-06: what the validator needs to check signals, or null when detection
     * is off for this reader's brief: the switch, the pipeline flag, the reader
     * has not agreed to the wording the attention feature needs, or (PR #122
     * review) any other sender whose content is in this prompt has not. The
     * detection prompt asks the model to classify every line, so it is only
     * sent when every one of those senders allows it; otherwise the brief uses
     * the plain 4-05 prompt and gets no signals.
     *
     * @param  \Illuminate\Support\Collection<int, Message>  $messages
     */
    private function attentionContext($messages, User $reader): ?AttentionContext
    {
        if (! AttentionSignal::enabled() || ! $this->consent->canTrigger($reader, AiFeature::ATTENTION)) {
            return null;
        }

        $facts = [];
        foreach ($messages as $message) {
            $viewer = (int) $message->sender_user_id === (int) $reader->id;
            $allowed = $viewer || $this->consent->canProcessContentOf($message->sender, AiFeature::ATTENTION);
            if (! $allowed) {
                return null;
            }
            $facts[(int) $message->id] = [
                'viewer' => $viewer,
                'day' => ($message->created_at ?? now())->copy()->utc()->format('Y-m-d'),
                'allowed' => true,
            ];
        }

        return new AttentionContext($facts);
    }

    /**
     * Inside the storing transaction: takes the signal (and its date) off every
     * item whose reader or message sender no longer allows the attention
     * feature. The item itself stays; Catch Up consent was checked just before.
     *
     * @param  array<int, array<string, mixed>>|null  $items
     * @param  array<int, int>  $senderOf  message id => sender id
     * @return array<int, array<string, mixed>>|null
     */
    private function withoutRefusedSignals(?array $items, int $readerId, array $senderOf): ?array
    {
        if ($items === null) {
            return null;
        }

        return array_map(function (array $item) use ($readerId, $senderOf) {
            if (! isset($item['signal'])) {
                return $item;
            }
            $sender = $senderOf[(int) $item['messageId']] ?? null;
            if ($sender !== null && $this->consent->stillAllowsContentOf([$readerId, $sender], AiFeature::ATTENTION, lock: true)) {
                return $item;
            }
            unset($item['signal'], $item['dueOn']);

            return $item;
        }, $items);
    }

    private function recordSuccess(string $lockDomain, int $written, string $correlationId): void
    {
        PipelineHeartbeat::query()->updateOrCreate(
            ['lock_domain' => $lockDomain],
            [
                'completed_at' => now(),
                'row_count' => $written,
                'correlation_id' => $correlationId,
                'skip_streak' => 0,
                'last_skip_at' => null,
            ],
        );
    }

    private function recordSkip(string $lockDomain): void
    {
        $row = PipelineHeartbeat::query()->firstOrCreate(
            ['lock_domain' => $lockDomain],
            ['skip_streak' => 0],
        );
        $row->forceFill([
            'skip_streak' => ((int) $row->skip_streak) + 1,
            'last_skip_at' => now(),
        ])->save();
    }

    private function oneLine(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
}
