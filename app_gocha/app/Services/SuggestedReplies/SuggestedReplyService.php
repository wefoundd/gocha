<?php

namespace App\Services\SuggestedReplies;

use App\Models\CatchUpBrief;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\SuggestedReply;
use App\Models\User;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\Ai\Pipeline\AiReservation;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Services\CatchUp\Attention\AttentionSignal;
use App\Services\CatchUp\Items\AttentionItemSource;
use App\Services\CatchUp\Items\CatchUpItemVisibility;
use App\Services\CatchUp\VisibleMessages;
use App\Support\AppLanguage;
use App\Support\MessagePreview;
use App\Support\MessageType;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 4-07 suggested replies (docs/design/ai-pipeline.md section 17): up to three
 * short replies the reader could send to a question that is still open in a
 * chat.
 *
 * - Only for a chat 4-06 flagged: the reader has an open, undismissed,
 *   visible `question` item there (AttentionItemSource + CatchUpItemVisibility,
 *   the same list as the Catch Up tab). Nothing else ever costs a call.
 * - Lazy: made when the reader's app asks for them (GET
 *   /api/conversations/{id}/suggested-replies), one call through AiGate as
 *   feature `suggested_replies`, then kept in `suggested_replies` (one row per
 *   reader and chat). The row is served only while the question is the same
 *   and `source_hash` still equals what the prompt would hold now, so a newer
 *   message, a deleted or hidden one, a block or a sender's withdrawal makes
 *   it stale at once.
 * - The one-call-per-window brake and the reader's "hide" are cache markers
 *   (lastGenerationKey, dismissalKey), not columns: the row is deleted by
 *   purges, deletes for everyone and whenever the context goes, and they must
 *   outlive it. At most `max_in_flight` calls per person run at once.
 * - This class only ever reads messages and writes its own table. It has no
 *   way to send one: the app sends a suggestion the reader tapped through the
 *   normal send endpoint, like typed text.
 *
 * Consent (AiConsent, feature `suggested_replies`, version 2): the reader may
 * trigger it; the sender of the question must allow it or nothing is made;
 * other senders' lines are in the prompt only if they allow it (their lines
 * are left out otherwise); everyone in the prompt is asked again, rows
 * locked, before the options are stored.
 */
class SuggestedReplyService
{
    public function __construct(
        private MeteredOpenAiClient $openAi,
        private SuggestedReplyValidator $validator,
        private AiGate $gate,
        private AiConsent $consent,
        private AttentionItemSource $items,
        private CatchUpItemVisibility $visibility,
    ) {
    }

    /** The feature's own switch, and the AI pipeline flag (the call is paid through AiGate). */
    public static function enabled(): bool
    {
        return (bool) config('gocha.suggested_replies.enabled', false)
            && (bool) config('gocha.ai_pipeline.enabled', false);
    }

    /** On, and this person agreed to the wording the feature needs. */
    public function availableTo(User $reader): bool
    {
        return self::enabled() && $this->consent->canTrigger($reader, AiFeature::SUGGESTED_REPLIES);
    }

    /**
     * The reader's suggestions for this chat, made now if they are missing or
     * stale. Null when there is nothing to show: no open question, hidden by
     * the reader, refused by a budget, or the model's answer was unusable.
     * The caller has checked that the reader may open the chat.
     *
     * @return array{id: int, messageId: int, options: list<string>}|null
     */
    public function suggestionsFor(User $reader, Conversation $conversation, string $correlationId): ?array
    {
        if (! $this->availableTo($reader)) {
            return null;
        }

        $readerId = (int) $reader->id;
        $conversationId = (int) $conversation->id;
        $existing = SuggestedReply::query()->where('user_id', $readerId)->where('conversation_id', $conversationId)->first();

        $language = AppLanguage::normalize((string) ($reader->language ?? '')) ?? AppLanguage::DEFAULT;
        $questionId = $this->openQuestion($reader, $conversationId);
        if ($questionId !== null && Cache::has(self::dismissalKey($readerId, $conversationId, $questionId))) {
            // The reader hid the chips for this question. Nothing is shown or made again for
            // it; the marker is in the cache, so it outlives the row (purges, delete for everyone).
            $existing?->delete();

            return null;
        }
        $context = $questionId !== null && SuggestedReplyRules::covers($language)
            ? $this->context($reader, $conversationId, $questionId, $language)
            : null;
        if ($context === null) {
            // Answered, dismissed in Catch Up, no longer visible or no longer allowed:
            // what was written for it is of no use and is not kept.
            $existing?->delete();

            return null;
        }

        if ($existing
            && (int) $existing->message_id === $questionId
            && hash_equals((string) $existing->source_hash, $context['hash'])) {
            return $this->payload($existing);
        }

        // Stale or missing. At most one generation per reader and chat per window (the
        // time is in the cache, not on the row: a deleted row must not reset it), and not
        // again for a prompt that just failed.
        $minRefresh = max(0, (int) config('gocha.suggested_replies.min_refresh_seconds', 60));
        $lastKey = self::lastGenerationKey($readerId, $conversationId);
        $last = Cache::get($lastKey);
        if ($minRefresh > 0 && is_int($last) && $last > now()->getTimestamp() - $minRefresh) {
            return null;
        }
        $failureKey = 'ai:suggested_replies:failed:'.$readerId.':'.$conversationId;
        if (Cache::get($failureKey) === $context['hash']) {
            return null;
        }

        // Two devices opening the chat at once pay for one call.
        $lock = Cache::lock('suggested-replies:'.$readerId.':'.$conversationId, 45);
        if (! $lock->get()) {
            return null;
        }
        // And one person has at most `max_in_flight` calls running (several chats opened
        // at once): the others get nothing now and ask again with the next message.
        $slot = $this->inFlightSlot($readerId);
        if ($slot === null) {
            $lock->release();

            return null;
        }

        try {
            $dropped = [];
            try {
                // 4-04: the chat lines and the style examples are untrusted data in marked blocks.
                $prompt = SuggestedReplyPrompt::build(
                    PromptBuilder::for(new PromptSpec(SuggestedReplyPrompt::FEATURE, SuggestedReplyPrompt::system($language))),
                    $language,
                    $questionId,
                    $context['entries'],
                    $context['style'],
                );
                $decoded = $this->gate->run(
                    AiFeature::SUGGESTED_REPLIES,
                    $reader,
                    function (AiReservation $reservation) use ($prompt, $lastKey, $minRefresh) {
                        // The gate let the call through: it counts against the window, whatever comes back.
                        if ($minRefresh > 0) {
                            Cache::put($lastKey, now()->getTimestamp(), $minRefresh + 5);
                        }

                        return $this->openAi->chatJsonFor($reservation, $prompt, 'suggested-replies');
                    },
                    $conversationId,
                    $correlationId,
                    AiGate::promptBytes($prompt->messages),
                )->json;
                $options = $this->validator->validate($decoded, $language, $context['senders'], $dropped);
            } catch (AiRefusedException) {
                // A budget, the breaker or consent said no before anything was sent: not a failure.
                return null;
            } catch (Throwable $e) {
                Cache::put($failureKey, $context['hash'], max(60, (int) config('gocha.suggested_replies.failure_cooldown_seconds', 900)));
                Log::warning('gocha.suggested_replies.failed', [
                    'correlation_id' => $correlationId,
                    'user_id' => $readerId,
                    'conversation_id' => $conversationId,
                    'error' => $e::class,
                ]);

                return null;
            }

            try {
                $row = $this->store($readerId, $conversationId, $questionId, $language, $context, $options);
            } catch (Throwable $e) {
                // Lost a race (a lock wait timeout, or InnoDB picked this transaction as a
                // deadlock victim): the options are a cache, so the reader gets none now.
                Log::warning('gocha.suggested_replies.store_failed', [
                    'correlation_id' => $correlationId,
                    'user_id' => $readerId,
                    'conversation_id' => $conversationId,
                    'error' => $e::class,
                ]);
                $row = null;
            }

            Log::info($row ? 'gocha.suggested_replies.written' : 'gocha.suggested_replies.discarded', [
                'correlation_id' => $correlationId,
                'user_id' => $readerId,
                'conversation_id' => $conversationId,
                'message_id' => $questionId,
                'options' => count($options),
                'dropped' => $dropped,
            ]);

            return $row ? $this->payload($row) : null;
        } finally {
            $slot->release();
            $lock->release();
        }
    }

    /** When the reader's last call for this chat went out (unix seconds). */
    public static function lastGenerationKey(int $readerId, int $conversationId): string
    {
        return 'suggested-replies:last:'.$readerId.':'.$conversationId;
    }

    /** The reader hid the chips for this question of this chat. */
    public static function dismissalKey(int $readerId, int $conversationId, int $questionId): string
    {
        return 'suggested-replies:dismissed:'.$readerId.':'.$conversationId.':'.$questionId;
    }

    /** One of the reader's `max_in_flight` call slots, or null when all are taken. */
    private function inFlightSlot(int $readerId): ?Lock
    {
        $slots = max(1, (int) config('gocha.suggested_replies.max_in_flight', 2));
        for ($i = 0; $i < $slots; $i++) {
            $slot = Cache::lock('suggested-replies:inflight:'.$readerId.':'.$i, 45);
            if ($slot->get()) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * The reader hides the chips for the question they answer: a cache marker
     * per reader, chat and question (no text in it), so the same question is
     * not shown or paid for again, also after the row is deleted by a purge or
     * a delete for everyone. The options are deleted. A new question starts
     * fresh. False when there is nothing to hide.
     */
    public function dismiss(User $reader, Conversation $conversation): bool
    {
        $readerId = (int) $reader->id;
        $conversationId = (int) $conversation->id;
        $row = SuggestedReply::query()->where('user_id', $readerId)->where('conversation_id', $conversationId)->first();
        $questionId = $row ? (int) $row->message_id : $this->openQuestion($reader, $conversationId);
        if ($questionId === null) {
            return false;
        }

        Cache::put(
            self::dismissalKey($readerId, $conversationId, $questionId),
            true,
            max(3600, (int) config('gocha.suggested_replies.dismissal_ttl_seconds', 7 * 24 * 3600)),
        );
        $row?->delete();

        return true;
    }

    /**
     * Of these chats, the ones where suggestions may be asked for now: the
     * reader has an open question there (openQuestion), not hidden, whose
     * sender allows the feature. A cheap superset of what a read would make
     * (the read checks everything again); the app asks only for these.
     *
     * @param  list<int>  $conversationIds
     * @return list<int>
     */
    public function flaggedConversationIds(User $reader, array $conversationIds): array
    {
        $language = AppLanguage::normalize((string) ($reader->language ?? '')) ?? AppLanguage::DEFAULT;
        if ($conversationIds === [] || ! $this->availableTo($reader) || ! SuggestedReplyRules::covers($language)) {
            return [];
        }

        $questions = $this->openQuestions($reader, $conversationIds);
        if ($questions === []) {
            return [];
        }
        $senders = Message::query()->whereIn('id', array_values($questions))->with('sender')->get(['id', 'sender_user_id'])->keyBy('id');

        $flagged = [];
        foreach ($questions as $conversationId => $questionId) {
            $message = $senders->get($questionId);
            if (! $message
                || (int) $message->sender_user_id === (int) $reader->id
                || ! $this->consent->canProcessContentOf($message->sender, AiFeature::SUGGESTED_REPLIES)
                || Cache::has(self::dismissalKey((int) $reader->id, $conversationId, $questionId))) {
                continue;
            }
            $flagged[] = $conversationId;
        }

        return $flagged;
    }

    /**
     * The newest question in this chat that is open for the reader right now:
     * from their Catch Up brief, with the `question` signal, not resolved, not
     * dismissed, and its message still visible to them. A "needs attention"
     * item without a signal does not count: it was never classified as a
     * question (detection off for that brief, or its sender or the reader
     * below consent version 2), and it has no resolution rule, so it would be
     * paid for again after the reader answered.
     */
    private function openQuestion(User $reader, int $conversationId): ?int
    {
        return $this->openQuestions($reader, [$conversationId])[$conversationId] ?? null;
    }

    /**
     * openQuestion for several chats at once (the same queries, batched).
     *
     * @param  list<int>  $conversationIds
     * @return array<int, int> conversation id => the newest open question's message id
     */
    private function openQuestions(User $reader, array $conversationIds): array
    {
        // The flag is Catch Up output. (Detection being off, or the reader below the
        // consent version it needs, leaves the items without a signal: itemsFor.)
        if (! $this->consent->canShowOutputTo($reader, AiConsent::CATCH_UP)) {
            return [];
        }

        $wanted = array_flip(array_map('intval', $conversationIds));
        $open = [];
        foreach (array_chunk(array_keys($wanted), 500) as $chunk) {
            $briefs = CatchUpBrief::query()
                ->where('user_id', $reader->id)
                ->whereIn('conversation_id', $chunk)
                ->with('conversation')
                ->get();
            if ($briefs->isEmpty()) {
                continue;
            }

            foreach ($this->visibility->filter($reader, $this->items->itemsFor($reader, $briefs)) as $item) {
                if ($item->signal !== AttentionSignal::QUESTION || $item->messageId === null || ! isset($wanted[$item->conversationId])) {
                    continue;
                }
                $open[$item->conversationId] = max($open[$item->conversationId] ?? 0, (int) $item->messageId);
            }
        }

        return $open;
    }

    /**
     * What the prompt would hold now, or null when no prompt may be built: the
     * question is not visible to the reader, is the reader's own, or its
     * sender does not allow this feature.
     *
     * @return array{entries: list<array{ref: string, who: string, text: string, viewer: bool}>, style: list<string>, senders: list<string>, people: list<int>, hash: string}|null
     */
    private function context(User $reader, int $conversationId, int $questionId, string $language): ?array
    {
        $readerId = (int) $reader->id;
        $visible = VisibleMessages::query($conversationId, $reader);

        $question = (clone $visible)->whereKey($questionId)->with('sender')->first();
        if (! $question
            || (int) $question->sender_user_id === $readerId
            || ! $this->consent->canProcessContentOf($question->sender, AiFeature::SUGGESTED_REPLIES)) {
            return null;
        }

        $limit = max(1, (int) config('gocha.suggested_replies.context_messages', 8));
        $messages = (clone $visible)->with('sender')->orderByDesc('id')->limit($limit)->get()->reverse()->values();
        $latestId = (int) ($messages->last()?->id ?? $questionId);
        if (! $messages->contains('id', $questionId)) {
            // Older than the window: it leads, the newest messages follow.
            $messages = $messages->prepend($question)->values();
        }
        // Only lines whose sender allows this feature; the others are left out.
        $messages = $this->consent->filterMessages($messages, AiFeature::SUGGESTED_REPLIES);

        $entries = [];
        $senders = [];
        foreach ($messages as $message) {
            $viewer = (int) $message->sender_user_id === $readerId;
            $who = (string) ($message->sender?->chatDisplayName() ?? 'Member');
            $entries[] = [
                'ref' => PromptBuilder::messageReference((int) $message->id),
                'who' => $who,
                'text' => $this->lineOf($message),
                'viewer' => $viewer,
            ];
            if (! $viewer) {
                $senders[$who] = true;
            }
        }

        // The reader's own recent typed messages in this chat: how they write.
        $styleRows = (clone $visible)
            ->where('sender_user_id', $readerId)
            ->where('type', MessageType::TEXT)
            ->where('id', '<', $questionId)
            ->orderByDesc('id')
            ->limit(max(0, (int) config('gocha.suggested_replies.style_messages', 5)))
            ->get(['id', 'body']);
        $style = [];
        foreach ($styleRows as $row) {
            $line = $this->oneLine((string) $row->body);
            if ($line !== '') {
                $style[(int) $row->id] = $line;
            }
        }

        return [
            'entries' => $entries,
            'style' => array_values($style),
            'senders' => array_keys($senders),
            'people' => $messages->pluck('sender_user_id')->push($readerId)->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'hash' => hash('sha256', (string) json_encode([
                $language,
                $questionId,
                // Any newer message the reader can see makes the row stale, also one that is not in the prompt.
                $latestId,
                array_map(fn (array $entry) => [$entry['ref'], $entry['text']], $entries),
                $style,
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
        ];
    }

    /**
     * Stored only if the reader and every sender in the prompt still allow it
     * (user rows locked, the 4-02 pattern: a withdrawal saved meanwhile waits
     * and its purge then deletes the row) and the question was not deleted for
     * everyone meanwhile (its row locked: the deletion either came first, or
     * comes after this commit and deletes the row). A chat that was deleted
     * meanwhile stores nothing either.
     *
     * @param  array{people: list<int>, hash: string}  $context
     * @param  list<string>  $options
     */
    private function store(int $readerId, int $conversationId, int $questionId, string $language, array $context, array $options): ?SuggestedReply
    {
        return DB::transaction(function () use ($readerId, $conversationId, $questionId, $language, $context, $options) {
            // Lock order (docs/design/orders.md section 5, realtime.md section 4): the
            // conversation first, then users, then the message. The insert below takes
            // a shared foreign-key lock on the conversation anyway; taking it first means
            // a message being sent (conversation row, then its sender) waits for this
            // instead of deadlocking with it.
            if (! Conversation::query()->whereKey($conversationId)->sharedLock()->exists()) {
                return null;
            }
            if (! $this->consent->stillAllowsContentOf($context['people'], AiFeature::SUGGESTED_REPLIES, lock: true)) {
                return null;
            }
            if (! Message::query()->whereKey($questionId)->whereNull('deleted_at')->lockForUpdate()->exists()) {
                return null;
            }

            SuggestedReply::query()->upsert(
                [[
                    'user_id' => $readerId,
                    'conversation_id' => $conversationId,
                    'message_id' => $questionId,
                    'source_hash' => $context['hash'],
                    'language' => $language,
                    'options' => json_encode(array_values($options), JSON_UNESCAPED_UNICODE),
                    'generated_at' => now(),
                ]],
                ['user_id', 'conversation_id'],
                ['message_id', 'source_hash', 'language', 'options', 'generated_at'],
            );

            return SuggestedReply::query()->where('user_id', $readerId)->where('conversation_id', $conversationId)->first();
        });
    }

    /** @return array{id: int, messageId: int, options: list<string>} */
    private function payload(SuggestedReply $row): array
    {
        $options = array_values(array_filter(is_array($row->options) ? $row->options : [], fn ($option) => is_string($option) && $option !== ''));

        return [
            'id' => (int) $row->id,
            'messageId' => (int) $row->message_id,
            'options' => array_slice($options, 0, SuggestedReplyValidator::MAX_OPTIONS),
        ];
    }

    /** One message as one line of the prompt: its text, or what it is ("[Photo]"). */
    private function lineOf(Message $message): string
    {
        $text = $this->oneLine((string) $message->body);
        if ($text !== '' && ! MessageType::isInteractive((string) $message->type) && ! MessageType::isCommerce((string) $message->type)) {
            return $text;
        }

        return '['.$this->oneLine(MessagePreview::for($message)).']';
    }

    private function oneLine(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
}
