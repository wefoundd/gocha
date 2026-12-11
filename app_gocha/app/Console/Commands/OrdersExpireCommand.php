<?php

namespace App\Console\Commands;

use App\Services\Commerce\CommerceService;
use Illuminate\Console\Command;

/**
 * Every minute (docs/design/orders.md): unpaid orders past their payment
 * window expire and give back stock and slots, and reservation requests the
 * business never answered before the start time are cancelled. Each row is
 * checked again under its lock, so a second run changes nothing.
 */
class OrdersExpireCommand extends Command
{
    protected $signature = 'gocha:orders-expire';

    protected $description = 'Expire unpaid orders and close unanswered reservation requests.';

    public function handle(CommerceService $commerce): int
    {
        $this->info('orders_expired='.$commerce->expireDueOrders());
        $this->info('reservations_closed='.$commerce->closeUnansweredReservations());

        return self::SUCCESS;
    }
}
