<?php

namespace App\Jobs\Payments;

use App\Services\Payments\RefundService;
use App\Services\Payments\StripeGatewayException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Refund an order 3-10 flagged `refund_requested` (3-14, design section 4).
 * Carries the order id only. Idempotent per order: the refund row is made
 * under the order lock and Stripe is called with the key
 * `gocha:order:{id}:refund:{n}`, so running this twice refunds once.
 *
 * It never throws: on a `sync` queue it runs inside the request that
 * cancelled the order, which must not fail because Stripe was slow. What it
 * could not do is retried by RefundService::sweep every minute.
 */
class RefundOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $orderId) {}

    public function handle(RefundService $refunds): void
    {
        try {
            $refunds->refundRequested($this->orderId);
        } catch (Throwable $e) {
            Log::warning('gocha.payments.refund_retry_later', [
                'order_id' => $this->orderId,
                'error' => $e instanceof StripeGatewayException ? $e->getMessage() : $e::class,
            ]);
            if (! $e instanceof StripeGatewayException) {
                report($e);
            }
        }
    }
}
