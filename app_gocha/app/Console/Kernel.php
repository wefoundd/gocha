<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('gocha:catch-up-generate')
            ->everyFiveMinutes()
            ->withoutOverlapping(4);

        $schedule->command('gocha:catch-up-watchdog')
            ->everyTenMinutes();

        // AI budget reservations whose worker died before settling (docs/design/ai-pipeline.md
        // section 5). A no-op while nothing is reserved, so it runs with the pipeline flag off too.
        $schedule->command('gocha:ai-reservations-expire')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        // AI consent withdrawals whose purge failed or never ran (4-02, docs/design/ai-consent.md
        // section 6): `users.ai_purge_pending_at` is still set. A no-op while nothing is pending.
        $schedule->command('gocha:ai-consent-purge-retry')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        // Retrieval (4-03, docs/design/ai-retrieval.md): chunks of messages deleted for
        // everyone while the feature was switched off. A no-op while the index is empty.
        $schedule->command('gocha:ai-retrieval prune')
            ->daily()
            ->withoutOverlapping(30);

        $schedule->command('gocha:status-prune')
            ->hourly()
            ->withoutOverlapping(10);

        // Expired device tokens are already rejected; this only removes the
        // rows (retired predecessors, idle tokens) a day after they expired.
        $schedule->command('sanctum:prune-expired --hours=24')
            ->daily();

        // AI business drafts and menu uploads past their retention (3-05).
        $schedule->command('gocha:business-drafts-prune')
            ->daily()
            ->withoutOverlapping(30);

        // Successors from an account switch that the client never stored.
        $schedule->command('gocha:device-tokens-prune')
            ->daily();

        // Ring timeouts the delayed job did not handle, and calls left open
        // (docs/design/calls-backend.md). While calls are off it closes every live call.
        $schedule->command('gocha:calls-sweep')
            ->everyMinute()
            ->withoutOverlapping(2);

        // Unpaid orders past their payment window give back stock and slots;
        // reservation requests nobody answered are closed (docs/design/orders.md).
        $schedule->command('gocha:orders-expire')
            ->everyMinute()
            ->withoutOverlapping(2);

        // Stripe events that failed or whose handler died, replayed with
        // backoff and a cap (docs/design/payments-stripe.md section 15).
        $schedule->command('gocha:payments-events-replay')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        // The payment ledger against Stripe, previous three UTC days
        // (docs/design/payments-stripe.md section 10). Does nothing without a Stripe key.
        $schedule->command('gocha:payments-reconcile')
            ->dailyAt('03:20')
            ->withoutOverlapping(60);
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
