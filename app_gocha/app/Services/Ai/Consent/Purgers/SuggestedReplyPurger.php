<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Models\Message;
use App\Models\SuggestedReply;
use App\Services\Ai\Consent\AiDerivedDataPurger;
use Carbon\CarbonInterface;

/**
 * 4-07: suggested replies that came from this person's AI processing.
 *
 * - The replies suggested to this person.
 * - Every reader's suggested replies in a chat this person wrote in: the
 *   prompt may have held their messages. The table is a cache, so the rows of
 *   the whole chat go (as CatchUpBriefPurger does with briefs) and are made
 *   again, without this person's lines, the next time a reader opens it.
 *
 * Both up to the withdrawal time, like the other purgers.
 */
class SuggestedReplyPurger implements AiDerivedDataPurger
{
    public function purge(int $userId, ?CarbonInterface $before = null): void
    {
        SuggestedReply::query()
            ->where('user_id', $userId)
            ->when($before !== null, fn ($query) => $query->where('generated_at', '<=', $before))
            ->delete();

        self::inChatsOf($userId)
            ->when($before !== null, fn ($query) => $query->where('generated_at', '<=', $before))
            ->delete();
    }

    /**
     * Every reader's suggested replies in the chats this person wrote in.
     *
     * @return \Illuminate\Database\Eloquent\Builder<SuggestedReply>
     */
    public static function inChatsOf(int $userId)
    {
        return SuggestedReply::query()
            ->whereIn('conversation_id', Message::query()->where('sender_user_id', $userId)->select('conversation_id'));
    }
}
