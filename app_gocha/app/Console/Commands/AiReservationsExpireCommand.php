<?php

namespace App\Console\Commands;

use App\Services\Ai\Pipeline\AiBudget;
use Illuminate\Console\Command;

/**
 * Closes AI ledger rows left `reserved` by a worker that died between reserve
 * and settle, and takes their estimate off the budget counters
 * (docs/design/ai-pipeline.md section 5). Idempotent: each row is claimed once.
 */
class AiReservationsExpireCommand extends Command
{
    protected $signature = 'gocha:ai-reservations-expire';

    protected $description = 'Mark AI budget reservations that were never settled as failed and release their estimate.';

    public function handle(AiBudget $budget): int
    {
        $closed = $budget->expireStale((int) config('gocha.ai_pipeline.stale_reservation_minutes', 15));
        $this->info('ai_reservations_expired='.$closed);

        return self::SUCCESS;
    }
}
