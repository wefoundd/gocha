<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\OrderDispute;
use App\Models\OrderRefund;
use App\Models\PaymentLedgerEntry;
use App\Support\LedgerEntryType;
use App\Support\RefundStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The daily check of the ledger against Stripe (3-14, design section 10),
 * `gocha:payments-reconcile`. Stripe is the truth:
 *
 *  - a balance transaction of one of our orders with no ledger row gets one;
 *  - a row whose amounts differ from Stripe's, a row Stripe does not have, a
 *    paid order with no matching charge, and a charge for an order we never
 *    marked paid are written to `payment_reconciliation_issues` and logged by
 *    id. Nothing here "fixes" an amount.
 *  - refunds that were asked for and not made are made, and refunds Stripe
 *    finished while a webhook was lost are settled, through RefundService
 *    (the same Stripe-read path the webhook uses).
 *
 * Safe to run any number of times: ledger rows are unique on the balance
 * transaction, issues on their fingerprint, refunds on their idempotency key.
 */
class ReconciliationService
{
    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly LedgerService $ledger,
        private readonly RefundService $refunds,
        private readonly PaymentIssues $issues,
    ) {}

    /**
     * @return array{accounts: int, transactions: int, added: int, issues: list<int>}
     */
    public function run(?int $days = null): array
    {
        $days = max(1, $days ?? (int) config('payments.reconcile.window_days', 3));
        // The previous whole UTC days, so a late item is seen on three runs.
        $to = CarbonImmutable::now('UTC')->startOfDay();
        $from = $to->subDays($days);

        $summary = ['accounts' => 0, 'transactions' => 0, 'added' => 0, 'issues' => []];

        $accounts = Order::query()
            ->whereNotNull('stripe_account_id')
            ->whereNotNull('payment_intent_id')
            ->where('updated_at', '>=', $from)
            ->distinct()
            ->pluck('stripe_account_id')
            ->merge(PaymentLedgerEntry::query()
                ->whereBetween('occurred_at', [$from, $to])
                ->distinct()
                ->pluck('stripe_account_id'))
            ->unique()
            ->sort()
            ->values();

        foreach ($accounts as $account) {
            $summary['accounts']++;
            try {
                $this->account((string) $account, $from, $to, $summary);
            } catch (StripeGatewayException $e) {
                $this->issue($summary, 'account_unreachable', 'account:'.$account.':'.$to->toDateString(), [
                    'stripe_account_id' => (string) $account,
                ], ['error' => $e->getMessage()]);
            }
        }

        $this->paidOrders($from, $to, $summary);
        $this->openRefunds($from, $summary);

        try {
            $this->platformFees($from, $to, $summary);
        } catch (StripeGatewayException $e) {
            $this->issue($summary, 'platform_unreachable', 'platform:'.$to->toDateString(), [], ['error' => $e->getMessage()]);
        }

        Log::info('gocha.payments.reconcile', [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'accounts' => $summary['accounts'],
            'transactions' => $summary['transactions'],
            'added' => $summary['added'],
            'issue_ids' => $summary['issues'],
        ]);

        return $summary;
    }

    /**
     * Steps 1 to 3 for one connected account.
     *
     * @param  array{accounts: int, transactions: int, added: int, issues: list<int>}  $summary
     */
    private function account(string $account, CarbonImmutable $from, CarbonImmutable $to, array &$summary): void
    {
        $seen = [];
        foreach ($this->stripe->listBalanceTransactions($account, $from->getTimestamp(), $to->getTimestamp()) as $bt) {
            $seen[] = (string) $bt['id'];
            $order = $this->orderFor($bt, $account);
            $known = PaymentLedgerEntry::query()->where('stripe_balance_transaction_id', $bt['id'])->exists();

            if (! $order && ! $known) {
                // Not one of ours (the business may use its Stripe account for
                // other sales), unless it names an order we never saw paid.
                $this->strayCharge($bt, $account, $summary);

                continue;
            }

            $summary['transactions']++;
            if ($order) {
                $this->catchUp($bt, $order, $summary);
            }
            $result = $this->ledger->record($bt, $account, $order, reconciled: true);
            if ($result['created']) {
                $summary['added']++;
            }
            if ($result['mismatch']) {
                $this->issue($summary, 'ledger_amount_mismatch', 'bt:'.$bt['id'], [
                    'order_id' => $order?->id,
                    'stripe_account_id' => $account,
                    'stripe_object_id' => (string) $bt['id'],
                ], ['stripeGross' => (int) $bt['amount'], 'stripeNet' => (int) $bt['net'], 'ledgerId' => $result['entry']->id]);
            }
            if ($order && $result['entry']->entry_type === LedgerEntryType::CHARGE && $order->paid_at === null) {
                $this->issue($summary, 'paid_at_stripe_not_in_gocha', 'order:'.$order->id, [
                    'order_id' => (int) $order->id,
                    'stripe_account_id' => $account,
                    'stripe_object_id' => $bt['source'] ?? null,
                ]);
            }
        }

        PaymentLedgerEntry::query()
            ->where('stripe_account_id', $account)
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<', $to)
            ->whereNotIn('stripe_balance_transaction_id', $seen)
            ->get()
            ->each(fn (PaymentLedgerEntry $row) => $this->issue($summary, 'ledger_row_not_at_stripe', 'bt:'.$row->stripe_balance_transaction_id, [
                'order_id' => $row->order_id,
                'stripe_account_id' => $account,
                'stripe_object_id' => $row->stripe_balance_transaction_id,
            ], ['ledgerId' => $row->id]));
    }

    /**
     * A refund or dispute on one of our payments that no webhook told us
     * about. A refund is read from Stripe and settled like its webhook would
     * have; a dispute is reported (its own events carry what we record).
     *
     * @param  array<string, mixed>  $bt
     * @param  array{accounts: int, transactions: int, added: int, issues: list<int>}  $summary
     */
    private function catchUp(array $bt, Order $order, array &$summary): void
    {
        $source = (string) ($bt['source'] ?? '');

        if (str_starts_with($source, 're_') && ! OrderRefund::query()->where('stripe_refund_id', $source)->exists()) {
            $this->refunds->syncAll($order);
            $this->refunds->settle((int) $order->id);
        }

        if (str_starts_with($source, 'dp_') && ! OrderDispute::query()->where('stripe_dispute_id', $source)->exists()) {
            $this->issue($summary, 'dispute_not_recorded', 'dispute:'.$source, [
                'order_id' => (int) $order->id,
                'stripe_account_id' => $order->stripe_account_id,
                'stripe_object_id' => $source,
            ]);
        }
    }

    /**
     * Step 4: every order paid by card in the window has a charge of exactly
     * its total in the ledger.
     *
     * @param  array{accounts: int, transactions: int, added: int, issues: list<int>}  $summary
     */
    private function paidOrders(CarbonImmutable $from, CarbonImmutable $to, array &$summary): void
    {
        Order::query()
            ->whereNotNull('stripe_account_id')
            ->whereNotNull('payment_intent_id')
            ->where('paid_at', '>=', $from)
            ->where('paid_at', '<', $to)
            ->orderBy('id')
            ->each(function (Order $order) use (&$summary) {
                $charge = PaymentLedgerEntry::query()
                    ->where('order_id', $order->id)
                    ->where('entry_type', LedgerEntryType::CHARGE)
                    ->first();

                if (! $charge) {
                    $this->issue($summary, 'paid_order_without_charge', 'order:'.$order->id, [
                        'order_id' => (int) $order->id,
                        'stripe_account_id' => $order->stripe_account_id,
                        'stripe_object_id' => $order->payment_intent_id,
                    ]);
                } elseif ((int) $charge->gross_minor !== (int) $order->total_minor || $charge->currency !== $order->currency) {
                    $this->issue($summary, 'charge_amount_mismatch', 'order:'.$order->id, [
                        'order_id' => (int) $order->id,
                        'stripe_account_id' => $order->stripe_account_id,
                        'stripe_object_id' => $charge->stripe_object_id,
                    ], ['orderTotal' => (int) $order->total_minor, 'ledgerGross' => (int) $charge->gross_minor]);
                }
            });
    }

    /**
     * Step 5: refunds asked for and not finished. Read them again from Stripe
     * (a lost webhook), settle, and send what was never sent.
     *
     * @param  array{accounts: int, transactions: int, added: int, issues: list<int>}  $summary
     */
    private function openRefunds(CarbonImmutable $from, array &$summary): void
    {
        $ids = Order::query()
            ->whereNotNull('paid_at')
            ->whereNotNull('payment_intent_id')
            ->whereNotNull('stripe_account_id')
            ->whereNull('refunded_at')
            ->where(fn ($query) => $query
                ->whereNotNull('refund_requested_at')
                ->orWhereIn('id', OrderRefund::query()
                    ->whereIn('status', [RefundStatus::CREATED, RefundStatus::PENDING, RefundStatus::REQUIRES_ACTION])
                    ->orWhere('updated_at', '>=', $from)
                    ->select('order_id')))
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            try {
                $order = Order::query()->findOrFail($id);
                $this->refunds->syncAll($order);
                $order = $this->refunds->settle((int) $id);
                if ($order->needsRefund()) {
                    $this->refunds->refundRequested((int) $id);
                }
            } catch (Throwable $e) {
                $this->issue($summary, 'refund_check_failed', 'order:'.$id.':'.now('UTC')->toDateString(), [
                    'order_id' => (int) $id,
                ], ['error' => $e instanceof StripeGatewayException ? $e->getMessage() : class_basename($e)]);
            }
        }
    }

    /**
     * Step 6, the platform side: every application fee Stripe collected for
     * Gocha in the window is the fee its order carries, and the ledger's fee
     * line says the same.
     *
     * @param  array{accounts: int, transactions: int, added: int, issues: list<int>}  $summary
     */
    private function platformFees(CarbonImmutable $from, CarbonImmutable $to, array &$summary): void
    {
        foreach ($this->stripe->listApplicationFees($from->getTimestamp(), $to->getTimestamp()) as $fee) {
            $order = $fee['charge'] && $fee['account']
                ? Order::query()->where('charge_id', $fee['charge'])->where('stripe_account_id', $fee['account'])->first()
                : null;
            if (! $order) {
                continue;
            }

            if ($order->application_fee_id === null) {
                Order::query()->whereKey($order->id)->update(['application_fee_id' => $fee['id']]);
            }

            $ledgerFee = PaymentLedgerEntry::query()
                ->where('order_id', $order->id)
                ->where('entry_type', LedgerEntryType::CHARGE)
                ->value('gocha_fee_minor');

            if ((int) $fee['amount'] !== (int) $order->fee_minor || ($ledgerFee !== null && (int) $ledgerFee !== (int) $fee['amount'])) {
                $this->issue($summary, 'application_fee_mismatch', 'fee:'.$fee['id'], [
                    'order_id' => (int) $order->id,
                    'stripe_account_id' => (string) $fee['account'],
                    'stripe_object_id' => (string) $fee['id'],
                ], [
                    'expectedMinor' => (int) $order->fee_minor,
                    'actualMinor' => (int) $fee['amount'],
                    'ledgerMinor' => $ledgerFee,
                ]);
            }
        }
    }

    /**
     * A charge on a business's account that names one of our orders in its
     * metadata, for an order we do not hold as paid. Metadata is only a hint
     * (the business can edit it), so this is reported, never acted on.
     *
     * @param  array<string, mixed>  $bt
     * @param  array{accounts: int, transactions: int, added: int, issues: list<int>}  $summary
     */
    private function strayCharge(array $bt, string $account, array &$summary): void
    {
        $orderId = $bt['source_metadata']['order_id'] ?? null;
        if (
            ! in_array($bt['type'] ?? null, ['charge', 'payment'], true)
            || ! is_string($orderId)
            || ! ctype_digit($orderId)
            || ($bt['source_metadata']['env'] ?? null) !== app()->environment()
        ) {
            return;
        }

        $order = Order::query()->whereKey((int) $orderId)->where('stripe_account_id', $account)->first();
        if ($order && $order->paid_at === null) {
            $this->issue($summary, 'paid_at_stripe_not_in_gocha', 'order:'.$order->id, [
                'order_id' => (int) $order->id,
                'stripe_account_id' => $account,
                'stripe_object_id' => $bt['source'] ?? null,
            ]);
        }
    }

    /**
     * The order a balance transaction belongs to, through the Stripe ids we
     * stored ourselves (never through metadata).
     *
     * @param  array<string, mixed>  $bt
     */
    private function orderFor(array $bt, string $account): ?Order
    {
        $source = $bt['source'] ?? null;
        if (! is_string($source) || $source === '') {
            return null;
        }

        $orders = Order::query()->where('stripe_account_id', $account);

        if (in_array($bt['type'] ?? null, ['charge', 'payment'], true)) {
            return (clone $orders)->where('charge_id', $source)->first()
                ?? (is_string($bt['source_payment_intent'] ?? null)
                    ? (clone $orders)->where('payment_intent_id', $bt['source_payment_intent'])->first()
                    : null);
        }

        $orderId = OrderRefund::query()->where('stripe_refund_id', $source)->value('order_id')
            ?? OrderDispute::query()->where('stripe_dispute_id', $source)->value('order_id');
        if ($orderId) {
            return (clone $orders)->whereKey($orderId)->first();
        }

        // A refund or dispute we have no row for yet (its webhook was lost):
        // it belongs to the order whose PaymentIntent it is on.
        return is_string($bt['source_payment_intent'] ?? null)
            ? (clone $orders)->where('payment_intent_id', $bt['source_payment_intent'])->first()
            : null;
    }

    /**
     * @param  array{accounts: int, transactions: int, added: int, issues: list<int>}  $summary
     * @param  array{order_id?: int|null, stripe_account_id?: string|null, stripe_object_id?: string|null}  $ids
     * @param  array<string, int|string|bool|null>  $details
     */
    private function issue(array &$summary, string $type, string $subject, array $ids = [], array $details = []): void
    {
        $summary['issues'][] = (int) $this->issues->record($type, $subject, $ids, $details)->id;
    }
}
