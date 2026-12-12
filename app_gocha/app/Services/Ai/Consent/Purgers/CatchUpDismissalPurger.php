<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Models\CatchUpItemDismissal;
use App\Services\Ai\Consent\AiDerivedDataPurger;
use Carbon\CarbonInterface;

/**
 * 4-06: the Catch Up items this person dismissed. They say which AI items
 * the person was shown, so they go with the briefs when AI is turned off.
 * Other readers' rows hold only ids of their own choices and stay.
 */
class CatchUpDismissalPurger implements AiDerivedDataPurger
{
    public function purge(int $userId, ?CarbonInterface $before = null): void
    {
        CatchUpItemDismissal::query()
            ->where('user_id', $userId)
            ->when($before !== null, fn ($query) => $query->where('created_at', '<=', $before))
            ->delete();
    }
}
