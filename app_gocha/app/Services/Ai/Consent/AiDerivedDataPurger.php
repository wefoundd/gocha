<?php

namespace App\Services\Ai\Consent;

use Carbon\CarbonInterface;

/**
 * Deletes one kind of AI-derived data of one user after they withdrew AI
 * consent (4-02, docs/design/ai-consent.md). Registered in
 * `gocha.ai.consent.purgers` and run by the PurgeAiDerivedData job.
 *
 * Rules: safe to run twice and to run again after a failure half-way; ids
 * only in logs; no model call. A feature that stores anything derived from a
 * person's content (4-03: embeddings) adds its purger to the list.
 */
interface AiDerivedDataPurger
{
    /**
     * @param  CarbonInterface|null  $before  the withdrawal time: delete only what was
     *                                        made up to it, so data made after the person
     *                                        turned AI back on stays. Null: everything.
     */
    public function purge(int $userId, ?CarbonInterface $before = null): void;
}
