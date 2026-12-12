<?php

namespace App\Services\CatchUp\Items;

use App\Models\ConversationParticipant;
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
 * (CatchUpBriefGenerator::visibleMessagesQuery) plus membership, in one query.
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
        $ids = array_values(array_unique(array_filter(array_map(fn (CatchUpItem $item) => $item->messageId, $items))));
        $visible = [];

        if ($ids !== []) {
            $hidden = UserBlock::hiddenUserIdsFor((int) $reader->id);
            $messages = Message::query()
                ->whereIn('id', $ids)
                ->whereNull('deleted_at')
                ->whereDoesntHave('hides', fn ($query) => $query->where('user_id', $reader->id))
                ->when($hidden !== [], fn ($query) => $query->whereNotIn('sender_user_id', $hidden))
                ->whereIn('conversation_id', ConversationParticipant::query()->select('conversation_id')->where('user_id', $reader->id))
                ->with('sender')
                ->get(['id', 'conversation_id', 'sender_user_id']);

            foreach ($messages as $message) {
                if ($this->consent->canProcessMessage($message, AiConsent::CATCH_UP)) {
                    $visible[(int) $message->id] = (int) $message->conversation_id;
                }
            }
        }

        return array_values(array_filter($items, function (CatchUpItem $item) use ($visible) {
            if ($item->messageId === null) {
                // A brief from before 4-05: nothing to jump to, shown as it always was.
                return true;
            }

            // The message must also belong to the chat the item is filed under.
            return ($visible[$item->messageId] ?? null) === $item->conversationId;
        }));
    }
}
