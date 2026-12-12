<?php

namespace App\Services\CatchUp\Items;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\Pipeline\AiConsent;

/**
 * The read-time check of every Catch Up item (4-05): an item is shown only
 * while the message it points at is still one the reader can see and that
 * may be summarized. The brief was right when it was written; since then the
 * message may have been deleted for everyone, deleted by the reader for
 * themselves, its sender blocked (either way) or their AI consent withdrawn,
 * or the reader may have left the chat. The same rules as the prompt
 * (CatchUpBriefGenerator::visibleMessagesQuery) plus access to the chat, in
 * one query. Access is the shared rule (Conversation::scopeListedFor, as
 * Conversation::allowsParticipant): a participant row, and a broadcast list
 * only for its owner.
 */
class CatchUpItemVisibility
{
    public function __construct(private AiConsent $consent)
    {
    }

    /**
     * @param  list<CatchUpItem>  $items
     * @return list<CatchUpItem>
     */
    public function filter(User $reader, array $items): array
    {
        $visible = $this->visibleMessageIds(
            $reader,
            array_map(fn (CatchUpItem $item) => $item->messageId, $items),
        );

        return array_values(array_filter($items, function (CatchUpItem $item) use ($visible) {
            if ($item->messageId === null) {
                // A brief from before 4-05: nothing to jump to, shown as it always was.
                return true;
            }

            // The message must also belong to the chat the item is filed under.
            return ($visible[$item->messageId] ?? null) === $item->conversationId;
        }));
    }

    /**
     * Of these message ids, the ones the reader can see now and whose sender
     * still allows Catch Up, mapped to their conversation id. Also used for
     * the messages a brief was written from (the overall summary's check).
     * 4-08 "Find it" asks the same question for its feature (the sender must
     * allow retrieval instead of Catch Up).
     *
     * @param  array<int, int|null>  $ids
     * @return array<int, int> message id => conversation id
     */
    public function visibleMessageIds(User $reader, array $ids, string $feature = AiConsent::CATCH_UP): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => (int) $id, $ids), fn (int $id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $hidden = UserBlock::hiddenUserIdsFor((int) $reader->id);
        $visible = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $messages = Message::query()
                ->whereIn('id', $chunk)
                ->whereNull('deleted_at')
                ->whereDoesntHave('hides', fn ($query) => $query->where('user_id', $reader->id))
                ->when($hidden !== [], fn ($query) => $query->whereNotIn('sender_user_id', $hidden))
                ->whereIn('conversation_id', Conversation::query()->listedFor($reader)->select('conversations.id'))
                ->with('sender')
                ->get(['id', 'conversation_id', 'sender_user_id']);

            foreach ($messages as $message) {
                if ($this->consent->canProcessMessage($message, $feature)) {
                    $visible[(int) $message->id] = (int) $message->conversation_id;
                }
            }
        }

        return $visible;
    }
}
