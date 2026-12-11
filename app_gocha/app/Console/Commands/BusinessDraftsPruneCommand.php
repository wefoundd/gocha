<?php

namespace App\Console\Commands;

use App\Services\Business\Extraction\BusinessDraftService;
use Illuminate\Console\Command;

/**
 * Retention for AI business drafts (3-05): drafts and menu uploads older than
 * `gocha.business_extraction.retention_days` (30), files first, plus upload
 * files no row points to. Idempotent; scheduled daily.
 */
class BusinessDraftsPruneCommand extends Command
{
    protected $signature = 'gocha:business-drafts-prune';

    protected $description = 'Delete AI business drafts and menu uploads past their retention.';

    public function handle(BusinessDraftService $drafts): int
    {
        $removed = $drafts->prune();
        $this->info('business_drafts_pruned='.$removed['drafts'].' uploads_pruned='.$removed['uploads'].' orphan_files_pruned='.$removed['orphans']);

        return self::SUCCESS;
    }
}
