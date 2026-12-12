<?php

namespace App\Services\CatchUp\Items;

use App\Models\CatchUpBrief;
use App\Models\CatchUpItemDismissal;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\CatchUp\Attention\AttentionResolution;
use App\Services\CatchUp\Attention\AttentionSignal;
use App\Support\ConversationType;
use App\Support\MessageType;
use Illuminate\Support\Collection;

/**
 * 4-06 (docs/design/ai-pipeline.md section 15): the briefs' items with their
 * signal (question, promise, deadline), without the ones that are resolved
 * (AttentionResolution) or that the reader dismissed.
 *
 * With `gocha.attention.enabled` or the pipeline flag off, or for a reader
 * below consent version 2 (activeFor), it returns exactly what
 * BriefItemSource returns: no signal, nothing filtered.
 *
 * A signal is shown only while the reader may see output of the attention
 * feature and the sender of its message still allows it; otherwise the item
 * is the plain 4-05 item. CatchUpItemVisibility still runs on whatever this
 * returns.
 */
class AttentionItemSource implements CatchUpItemSource
{
    /** Message types the server writes on a person's behalf (MessageType): never an answer. */
    private const SERVER_WRITTEN_TYPES = [MessageType::CALL, MessageType::ORDER, MessageType::RESERVATION];

    public function __construct(private BriefItemSource $briefs, private AiConsent $consent)
    {
    }

    public function itemsFor(User $reader, Collection $briefs): array
    {
        if (! $this->activeFor($reader)) {
            return $this->briefs->itemsFor($reader, $briefs);
        }

        return $this->withoutDismissed($reader, $this->candidatesFor($reader, $briefs));
    }

    /**
     * Detection is on for this reader: the switch and the pipeline flag, and
     * the reader may see output of the attention feature (consent version 2).
     * Otherwise (PR #122 review) the reader gets exactly the 4-05 items and
     * response: no signals, no resolution rules, no dismissals, and the
     * dismissal routes are a 404.
     */
    public function activeFor(User $reader): bool
    {
        return AttentionSignal::enabled()
            && $this->consent->canShowOutputTo($reader, AiFeature::ATTENTION);
    }

    /**
     * The reader's open items, the dismissed ones included: what may be
     * dismissed, and what a dismissal may be taken back for.
     *
     * @param  Collection<int, CatchUpBrief>  $briefs
     * @return list<CatchUpItem>
     */
    public function candidatesFor(User $reader, Collection $briefs): array
    {
        $items = $this->briefs->itemsFor($reader, $briefs);
        if (! $this->activeFor($reader)) {
            return $items;
        }

        $items = $this->withSignals($reader, $briefs, $items);

        // The newest message the reader wrote in each chat that has an open question.
        $chats = array_values(array_unique(array_map(
            fn (CatchUpItem $item) => $item->conversationId,
            array_filter($items, fn (CatchUpItem $item) => $item->signal === AttentionSignal::QUESTION),
        )));
        $readerLatest = $chats === [] ? [] : Message::query()
            ->whereIn('conversation_id', $chats)
            ->where('sender_user_id', $reader->id)
            // Only what the reader wrote: a call log and an order or reservation card
            // are written by the server and answer nothing (PR #122 review).
            ->whereNotIn('type', self::SERVER_WRITTEN_TYPES)
            // Nor an automated business reply (4-10): the owner has not answered yet.
            ->whereNull('sender_kind')
            // Only messages a brief would show: the rule waits for the brief to see them.
            ->whereNull('deleted_at')
            ->whereDoesntHave('hides', fn ($query) => $query->where('user_id', $reader->id))
            ->groupBy('conversation_id')
            ->selectRaw('conversation_id, MAX(id) AS latest_id')
            ->pluck('latest_id', 'conversation_id')
            ->all();

        $briefByChat = $briefs->keyBy(fn (CatchUpBrief $brief) => (int) $brief->conversation_id);
        $now = now();

        return array_values(array_filter($items, function (CatchUpItem $item) use ($readerLatest, $briefByChat, $now) {
            if ($item->signal === null || $item->messageId === null) {
                return true;
            }
            $brief = $briefByChat->get($item->conversationId);

            return ! AttentionResolution::isResolved(
                $item->signal,
                $item->messageId,
                $item->dueOn,
                $brief?->conversation?->type === ConversationType::DM,
                (int) ($readerLatest[$item->conversationId] ?? 0),
                (int) ($brief?->source_message_id ?? 0),
                $now,
            );
        }));
    }

    /**
     * @param  list<CatchUpItem>  $items
     * @return list<CatchUpItem>
     */
    private function withoutDismissed(User $reader, array $items): array
    {
        $messageIds = array_values(array_unique(array_filter(array_map(fn (CatchUpItem $item) => $item->messageId, $items))));
        if ($messageIds === []) {
            return $items;
        }

        $dismissed = [];
        foreach (array_chunk($messageIds, 500) as $chunk) {
            $rows = CatchUpItemDismissal::query()
                ->where('user_id', $reader->id)
                ->whereIn('message_id', $chunk)
                ->get(['message_id', 'signal']);
            foreach ($rows as $row) {
                $dismissed[(int) $row->message_id.':'.$row->signal] = true;
            }
        }
        if ($dismissed === []) {
            return $items;
        }

        return array_values(array_filter($items, function (CatchUpItem $item) use ($dismissed) {
            $key = $item->dismissKey();
            if ($key === null) {
                return true;
            }
            foreach (AttentionSignal::equivalentKeys($key) as $equivalent) {
                if (isset($dismissed[$item->messageId.':'.$equivalent])) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Puts the stored signal and date on each item, where the reader may see
     * them and the message's sender still allows the attention feature.
     *
     * @param  Collection<int, CatchUpBrief>  $briefs
     * @param  list<CatchUpItem>  $items
     * @return list<CatchUpItem>
     */
    private function withSignals(User $reader, Collection $briefs, array $items): array
    {
        if (! $this->consent->canShowOutputTo($reader, AiFeature::ATTENTION)) {
            return $items;
        }

        // BriefItemSource ids are "<brief id>:<index in the brief's items>".
        $stored = [];
        foreach ($briefs as $brief) {
            foreach (array_values(is_array($brief->items) ? $brief->items : []) as $index => $raw) {
                if (is_array($raw) && AttentionSignal::isSignal($raw['signal'] ?? null)) {
                    $stored[$brief->id.':'.$index] = [
                        (string) $raw['signal'],
                        AttentionResolution::day($raw['dueOn'] ?? null)?->format('Y-m-d'),
                    ];
                }
            }
        }
        if ($stored === []) {
            return $items;
        }

        $messageIds = [];
        foreach ($items as $item) {
            if (isset($stored[$item->id]) && $item->messageId !== null) {
                $messageIds[] = $item->messageId;
            }
        }
        $allowed = [];
        foreach (array_chunk(array_values(array_unique($messageIds)), 500) as $chunk) {
            foreach (Message::query()->whereIn('id', $chunk)->with('sender')->get(['id', 'sender_user_id']) as $message) {
                if ($this->consent->canProcessMessage($message, AiFeature::ATTENTION)) {
                    $allowed[(int) $message->id] = true;
                }
            }
        }

        return array_map(function (CatchUpItem $item) use ($stored, $allowed) {
            if (! isset($stored[$item->id]) || $item->messageId === null || ! isset($allowed[$item->messageId])) {
                return $item;
            }
            // The kind was derived from the signal when the brief was written; never trusted apart.
            if (AttentionSignal::kindFor($stored[$item->id][0]) !== $item->kind) {
                return $item;
            }

            return $item->withSignal(...$stored[$item->id]);
        }, $items);
    }
}
