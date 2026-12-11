<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Services\Ai\Consent\AiDerivedDataPurger;
use App\Services\Business\Extraction\BusinessDraftService;
use Carbon\CarbonInterface;

/** The AI business drafts of this owner's listings and the menu files given for them (3-05). */
class BusinessDraftPurger implements AiDerivedDataPurger
{
    public function __construct(private BusinessDraftService $drafts) {}

    public function purge(int $userId, ?CarbonInterface $before = null): void
    {
        $this->drafts->purgeForOwner($userId, $before);
    }
}
