<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Models\CatchUpItemDismissal;
use App\Models\Message;
use App\Services\Ai\Consent\AiDerivedDataPurger;
use Carbon\CarbonInterface;

/**
 * 4-06: Catch Up dismissals that came from this person's AI processing.
 *
 * - The items this person dismissed: they say which AI items the person was
 *   shown.
 * - Every reader's dismissal of an item on a message this person sent (PR
 *   #122 review): the row exists because the model classified their message,
 *   so it is derived from their content and goes with it.
 *
 * Both up to the withdrawal time, like the other purgers.
 */
class CatchUpDismissalPurger implements AiDerivedDataPurger
{
    public function purge(int $userId, ?CarbonInterface $before = null): void
    {
        CatchUpItemDismissal::query()
            ->where('user_id', $userId)
            ->when($before !== null, fn ($query) => $query->where('created_at', '<=', $before))
            ->delete();

        self::onMessagesOf($userId)
            ->when($before !== null, fn ($query) => $query->where('created_at', '<=', $before))
            ->delete();
    }

    /**
     * Every reader's dismissals of items on messages this person sent.
     *
     * @return \Illuminate\Database\Eloquent\Builder<CatchUpItemDismissal>
     */
    public static function onMessagesOf(int $userId)
    {
        return CatchUpItemDismissal::query()
            ->whereIn('message_id', Message::query()->where('sender_user_id', $userId)->select('id'));
    }
}
