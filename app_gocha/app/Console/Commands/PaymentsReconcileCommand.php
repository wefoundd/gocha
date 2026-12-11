<?php

namespace App\Console\Commands;

use App\Services\Payments\Payments;
use App\Services\Payments\ReconciliationService;
use Illuminate\Console\Command;

/**
 * Daily (docs/design/payments-stripe.md section 10): compare the payment
 * ledger with Stripe over the previous three UTC days. Missing ledger rows are
 * added from Stripe; anything that does not match is written to
 * `payment_reconciliation_issues` and logged by id. Safe to run again.
 */
class PaymentsReconcileCommand extends Command
{
    protected $signature = 'gocha:payments-reconcile {--days= : Whole UTC days to check (default 3)}';

    protected $description = 'Reconcile the payment ledger against Stripe.';

    public function handle(ReconciliationService $reconciliation): int
    {
        if (! Payments::configured()) {
            $this->info('skipped=no_stripe_key');

            return self::SUCCESS;
        }

        $summary = $reconciliation->run($this->option('days') !== null ? (int) $this->option('days') : null);

        $this->info('accounts='.$summary['accounts']);
        $this->info('transactions='.$summary['transactions']);
        $this->info('added='.$summary['added']);
        $this->info('issues='.count($summary['issues']).($summary['issues'] ? ' ids='.implode(',', array_unique($summary['issues'])) : ''));

        return self::SUCCESS;
    }
}
