<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Commerce\CommerceService;
use Illuminate\Console\Command;

/**
 * Development only: mark an order paid without a payment, to try the
 * fulfilment steps before Stripe exists (3-14). Refuses to run anywhere but
 * `local` and `testing`. In production only the payment webhook marks an
 * order paid.
 */
class OrdersDevPayCommand extends Command
{
    protected $signature = 'gocha:orders-dev-pay {order : Order id}';

    protected $description = 'Development only: mark an order paid without a payment.';

    public function handle(CommerceService $commerce): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('This command runs only in local and testing environments.');

            return self::FAILURE;
        }

        $order = Order::query()->find((int) $this->argument('order'));
        if (! $order) {
            $this->error('Order not found.');

            return self::FAILURE;
        }

        $paid = $commerce->markOrderPaid(
            (int) $order->id,
            $order->payment_intent_id ?? 'pi_dev_'.$order->id,
            (int) $order->total_minor,
            (string) $order->currency,
        );
        $this->info('order='.$paid->id.' status='.$paid->status);

        return self::SUCCESS;
    }
}
