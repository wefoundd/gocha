<?php

namespace App\Services\CatchUp;

use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;

/**
 * The messages of a chat that one reader can see and that may therefore be
 * shown to a model on the reader's behalf (Catch Up briefs, 4-07 suggested
 * replies): never one deleted for everyone (the body is kept on the row),
 * never one the reader deleted for themselves, and never one from a person
 * blocked in either direction (the same rule as search and push), and never
 * one the 4-10 business assistant wrote (`sender_kind`). Sender
 * consent is asked separately (AiConsent::filterMessages).
 */
final class VisibleMessages
{
    /**
     * @return \Illuminate\Database\Eloquent\Builder<Message>
     */
    public static function query(int $conversationId, User $reader)
    {
        $hidden = UserBlock::hiddenUserIdsFor((int) $reader->id);

        return Message::query()
            ->where('conversation_id', $conversationId)
            ->whereNull('deleted_at')
            // 4-10: automated business replies are not anyone's words: never in a prompt
            // written for a reader (it would read as the owner speaking), never "an answer".
            ->whereNull('sender_kind')
            ->whereDoesntHave('hides', fn ($query) => $query->where('user_id', $reader->id))
            ->when($hidden !== [], fn ($query) => $query->whereNotIn('sender_user_id', $hidden));
    }
}
