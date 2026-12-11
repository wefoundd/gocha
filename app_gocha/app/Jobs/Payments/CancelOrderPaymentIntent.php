<?php

namespace App\Jobs\Payments;

use App\Services\Payments\OrderPaymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * An unpaid order was cancelled or expired: cancel its PaymentIntent so it
 * cannot be paid any more (3-14, design section 2.6). Best effort and never
 * throws; a payment that still gets through is a late payment and is refunded.
 */
class CancelOrderPaymentIntent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $orderId) {}

    public function handle(OrderPaymentService $payments): void
    {
        try {
            $payments->cancelIntent($this->orderId);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
