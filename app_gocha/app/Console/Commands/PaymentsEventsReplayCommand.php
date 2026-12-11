<?php

namespace App\Console\Commands;

use App\Services\Payments\Payments;
use App\Services\Payments\StripeWebhookService;
use Illuminate\Console\Command;

/**
 * Every 5 minutes (docs/design/payments-stripe.md section 15): Stripe events
 * that failed, or whose handler died mid-way (a `processing` claim older than
 * 5 minutes), are run again through the same handlers, with backoff and an
 * attempt cap (`payments.webhooks.replay_max_attempts`). Past the cap the
 * event is logged once with STRIPE_WEBHOOK_REPLAY_EXHAUSTED. Safe to run
 * twice at once: each event is claimed by one caller.
 */
class PaymentsEventsReplayCommand extends Command
{
    protected $signature = 'gocha:payments-events-replay {--limit=200 : Events looked at per run}';

    protected $description = 'Replay failed and stuck Stripe webhook events.';

    public function handle(StripeWebhookService $webhooks): int
    {
        if (! Payments::configured()) {
            $this->info('skipped=no_stripe_key');

            return self::SUCCESS;
        }

        $done = $webhooks->replayDue(max(1, (int) $this->option('limit')));

        $this->info('replayed='.$done['replayed']);
        $this->info('succeeded='.$done['succeeded']);
        $this->info('exhausted='.$done['exhausted']);

        return self::SUCCESS;
    }
}
