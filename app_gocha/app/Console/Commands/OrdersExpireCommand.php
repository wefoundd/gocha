<?php

namespace App\Console\Commands;

use App\Services\Commerce\CommerceService;
use App\Services\Payments\OrderPaymentService;
use App\Services\Payments\RefundService;
use Illuminate\Console\Command;

/**
 * Every minute (docs/design/orders.md): unpaid orders past their payment
 * window expire and give back stock and slots, and reservation requests the
 * business never answered before the start time are cancelled. Each row is
 * checked again under its lock, so a second run changes nothing.
 *
 * 3-14: before an order expires its PaymentIntent is cancelled, and an order
 * whose payment is in progress waits a little longer (OrderPaymentService::
 * mayExpire). Refunds that were asked for and not sent yet are sent.
 */
class OrdersExpireCommand extends Command
{
    protected $signature = 'gocha:orders-expire';

    protected $description = 'Expire unpaid orders and close unanswered reservation requests.';

    public function handle(CommerceService $commerce, OrderPaymentService $payments, RefundService $refunds): int
    {
        $this->info('orders_expired='.$commerce->expireDueOrders(500, fn (int $orderId) => $payments->mayExpire($orderId)));
        $this->info('reservations_closed='.$commerce->closeUnansweredReservations());
        $this->info('refunds_checked='.$refunds->sweep());

        return self::SUCCESS;
    }
}
