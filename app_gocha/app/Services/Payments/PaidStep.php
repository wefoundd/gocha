<?php

namespace App\Services\Payments;

use App\Exceptions\OrderException;
use App\Models\CommerceTransition;
use App\Models\Order;
use App\Services\Commerce\CommerceService;
use App\Support\CommerceReason;
use Illuminate\Support\Facades\Log;

/**
 * The paid step (3-14, design 3.2): `markOrderPaid` with what Stripe
 * received, the charge's ids and ledger row, and the late-payment refund.
 * Used by the `payment_intent.succeeded` webhook, by any event that proves a
 * payment, and by expiry when a succeeded intent's webhook never came
 * (OrderPaymentService::mayExpire). Safe to repeat.
 */
class PaidStep
{
    public function __construct(
        private readonly CommerceService $commerce,
        private readonly RefundService $refunds,
        private readonly LedgerService $ledger,
        private readonly PaymentIssues $issues,
    ) {}

    /**
     * It refuses an amount or currency that is not the order's; that is
     * recorded for a person and the order stays unpaid.
     *
     * @param  array<string, mixed>  $intent  a succeeded intent read from Stripe
     * @return string a short outcome code
     */
    public function apply(Order $order, array $intent): string
    {
        try {
            $paid = $this->commerce->markOrderPaid(
                (int) $order->id,
                (string) $intent['id'],
                (int) $intent['amount_received'],
                (string) $intent['currency'],
            );
        } catch (OrderException $e) {
            $this->issues->record('payment_refused', 'order:'.$order->id.':'.$e->errorCode, [
                'order_id' => (int) $order->id,
                'stripe_account_id' => $order->stripe_account_id,
                'stripe_object_id' => (string) $intent['id'],
            ], [
                'code' => $e->errorCode,
                'amountReceived' => (int) $intent['amount_received'],
                'currency' => (string) $intent['currency'],
            ]);

            return 'refused_'.strtolower($e->errorCode);
        }

        $charge = $intent['charge'] ?? null;
        Order::query()->whereKey($order->id)->update(array_filter([
            'charge_id' => $charge['id'] ?? ($intent['charge_id'] ?? null),
            'application_fee_id' => $charge['application_fee'] ?? null,
        ]) + ['last_payment_error' => null]);

        if (is_array($charge['balance_transaction'] ?? null)) {
            $this->ledger->record($charge['balance_transaction'], (string) $order->stripe_account_id, $order);
        }

        Log::info('gocha.payments.order_paid', ['order_id' => $order->id, 'status' => $paid->status]);

        // Paid after it was cancelled or expired: 3-10 recorded a late payment
        // and asked for the money to go back. Make sure that happened (the
        // queued job may already have done it; this is safe to repeat).
        if ($paid->needsRefund()) {
            $this->refunds->refundRequested((int) $order->id);
        }

        $late = CommerceTransition::query()
            ->where('subject_type', CommerceTransition::ORDER)
            ->where('subject_id', $order->id)
            ->where('reason', CommerceReason::LATE_PAYMENT)
            ->exists();

        return $late ? 'late_payment_refund' : 'paid';
    }
}
