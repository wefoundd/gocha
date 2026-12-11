<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Models\CatchUpBrief;
use App\Services\Ai\Consent\AiDerivedDataPurger;

/**
 * The Catch Up briefs written for this reader. Briefs other people already
 * have are not rewritten; their next refresh leaves this person's messages out.
 */
class CatchUpBriefPurger implements AiDerivedDataPurger
{
    public function purge(int $userId): void
    {
        CatchUpBrief::query()->where('user_id', $userId)->delete();
    }
}
