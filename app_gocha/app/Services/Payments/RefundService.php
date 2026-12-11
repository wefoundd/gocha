<?php

namespace App\Services\Payments;

use App\Exceptions\OrderException;
use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\User;
use App\Services\Commerce\CommerceService;
use App\Support\CommerceReason;
use App\Support\OrderStatus;
use App\Support\RefundStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Refunds (3-14, design section 4). Money goes back from the business's
 * Stripe balance; this class asks Stripe and records what Stripe says.
 *
 * - Every refund has a row in `order_refunds`, inserted under the order lock
 *   BEFORE Stripe is called. The sum of rows that still hold their amount can
 *   never exceed the payment, so two refunds at once cannot over-refund.
 * - The Stripe idempotency key is `gocha:order:{id}:refund:{n}`, n = the
 *   row's `seq`: a retry of the same row can never refund twice.
 * - An order becomes `refunded` only when refunds whose status at Stripe is
 *   `succeeded` cover the whole payment (`settle`). A pending refund (the
 *   business's balance is short) changes nothing; a partial refund never
 *   changes the status.
 * - Q9: `refund_application_fee` follows the order's own `fee_refundable`
 *   copy. A refund made in the Stripe Dashboard cannot return Gocha's fee, so
 *   `trueUpFee` returns the difference.
 */
class RefundService
{
    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly CommerceService $commerce,
        private readonly LedgerService $ledger,
        private readonly PaymentIssues $issues,
    ) {}

    /**
     * Refund in full an order 3-10 flagged (`needsRefund()`): a cancel, a
     * decline, a late payment, a deletion. The body of the RefundOrder job;
     * safe to run any number of times.
     */
    public function refundRequested(int $orderId): void
    {
        if (config('payments.refunds_paused') || ! Payments::configured()) {
            return;
        }

        $row = $this->commerce->withLockedOrder($orderId, function (Order $order) {
            if (! $order->needsRefund() || $order->payment_intent_id === null || $order->stripe_account_id === null) {
                return null;
            }

            $rows = $this->lockedRows($order);
            $system = $rows->where('source', RefundStatus::SOURCE_SYSTEM);

            // A row Stripe has not answered for yet: send that one again, with its own key.
            $unsent = $system->where('status', RefundStatus::CREATED)->whereNull('stripe_refund_id')->first();
            if ($unsent) {
                return $unsent;
            }

            $remaining = (int) $order->total_minor - $this->held($rows);
            if ($remaining <= 0) {
                return null;
            }

            $refused = $system->where('status', RefundStatus::FAILED)->count();
            if ($refused >= (int) config('payments.refunds.max_failed_attempts')) {
                $this->issues->record('refund_attempts_exhausted', 'order:'.$order->id, [
                    'order_id' => (int) $order->id,
                    'stripe_account_id' => $order->stripe_account_id,
                ], ['remainingMinor' => $remaining]);

                return null;
            }

            return $this->newRow($order, $rows, $remaining, RefundStatus::SOURCE_SYSTEM, null, null);
        });

        if ($row) {
            $this->resend($row);
        }
    }

    /**
     * The owner refunds part or all of a paid order. NULL amount: everything
     * not refunded yet.
     *
     * A refund Stripe did not answer (network, rate limit, 5xx) stays
     * `created`, still holding its amount, and is returned as pending: the
     * sweep sends it again with the same idempotency key. An owner tapping
     * again meanwhile re-sends that same row (same key), so a retap can never
     * make a second refund. Only a definitive refusal from Stripe frees the
     * amount (REFUND_REFUSED).
     *
     * @throws OrderException NOT_REFUNDABLE (409), REFUND_EXCEEDS_PAYMENT (422), REFUND_PENDING (409), REFUND_REFUSED (409)
     */
    public function refundByBusiness(Order $order, User $owner, ?int $amountMinor, ?string $note): OrderRefund
    {
        if (! Payments::configured()) {
            throw PaymentException::unavailable('Refunds are not available right now.');
        }

        $row = $this->commerce->withLockedOrder((int) $order->id, function (Order $locked) use ($owner, $amountMinor, $note) {
            if ($locked->paid_at === null || $locked->payment_intent_id === null || $locked->stripe_account_id === null) {
                throw new PaymentException('NOT_REFUNDABLE', 'This order has no card payment to refund.', 409, ['status' => $locked->status]);
            }

            $rows = $this->lockedRows($locked);

            // An earlier tap Stripe has not answered yet: that refund, again.
            $unsent = $rows->where('source', RefundStatus::SOURCE_BUSINESS)
                ->where('status', RefundStatus::CREATED)
                ->whereNull('stripe_refund_id')
                ->first();
            if ($unsent) {
                if ($amountMinor !== null && $amountMinor !== (int) $unsent->amount_minor) {
                    throw new PaymentException(
                        'REFUND_PENDING',
                        'A refund is still on its way to Stripe. Try again in a moment.',
                        409,
                        ['pendingMinor' => (int) $unsent->amount_minor],
                    );
                }

                return $unsent;
            }

            $remaining = (int) $locked->total_minor - $this->held($rows);
            $amount = $amountMinor ?? $remaining;
            if ($remaining <= 0 || $amount < 1 || $amount > $remaining) {
                throw new PaymentException(
                    'REFUND_EXCEEDS_PAYMENT',
                    'That is more than is left to refund on this order.',
                    422,
                    ['remainingMinor' => max(0, $remaining)],
                );
            }

            return $this->newRow($locked, $rows, $amount, RefundStatus::SOURCE_BUSINESS, $owner, $note);
        }, $owner);

        try {
            $row = $this->resend($row);
        } catch (StripeGatewayException) {
            // Stripe may or may not have made it. The row keeps its amount and
            // its key; the sweep (or the owner's next tap) sends it again, and
            // a webhook for a refund Stripe did make finds this row by seq.
            return $row->refresh();
        }

        if ($row->status === RefundStatus::FAILED) {
            throw new PaymentException('REFUND_REFUSED', 'Stripe did not accept this refund.', 409, ['reason' => $row->failure_reason]);
        }

        return $row;
    }

    /**
     * Store what Stripe says about one refund now, and its ledger row. The
     * refund comes from a Stripe read, never from a webhook body.
     *
     * @param  array<string, mixed>  $refund  StripeGateway refund shape
     */
    public function syncFromStripe(Order $order, array $refund): OrderRefund
    {
        $row = $this->commerce->withLockedOrder((int) $order->id, function (Order $locked) use ($refund) {
            $rows = $this->lockedRows($locked);
            $row = $rows->firstWhere('stripe_refund_id', $refund['id']);

            // Our own refund whose answer never arrived: the webhook got here first.
            $seq = $refund['metadata']['gocha_refund_seq'] ?? null;
            if (! $row && is_numeric($seq) && (string) ($refund['metadata']['order_id'] ?? '') === (string) $locked->id) {
                $row = $rows->where('seq', (int) $seq)->whereNull('stripe_refund_id')->first();
            }

            // Made in the Stripe Dashboard by the business.
            $row ??= new OrderRefund([
                'order_id' => $locked->id,
                'seq' => $this->nextSeq($rows),
                'source' => RefundStatus::SOURCE_DASHBOARD,
                'refund_application_fee' => false,
            ]);

            $status = RefundStatus::fromStripe($refund['status'] ?? null);
            $row->fill([
                'stripe_refund_id' => (string) $refund['id'],
                'amount_minor' => (int) $refund['amount'],
                'currency' => strtoupper((string) $refund['currency']),
                'status' => $status,
                'failure_reason' => isset($refund['failure_reason']) ? substr((string) $refund['failure_reason'], 0, 64) : null,
            ]);
            if ($status === RefundStatus::SUCCEEDED && $row->succeeded_at === null) {
                $row->succeeded_at = now();
            }
            if ($status !== RefundStatus::SUCCEEDED) {
                $row->succeeded_at = null;
            }
            $row->save();

            return $row;
        });

        if (is_array($refund['balance_transaction'] ?? null)) {
            $this->ledger->record($refund['balance_transaction'], (string) $order->stripe_account_id, $order);
        }

        if ($row->status === RefundStatus::FAILED) {
            $this->issues->record('refund_failed', 'refund:'.$row->stripe_refund_id, [
                'order_id' => (int) $order->id,
                'stripe_account_id' => $order->stripe_account_id,
                'stripe_object_id' => $row->stripe_refund_id,
            ], ['reason' => $row->failure_reason]);
        }

        return $row;
    }

    /** Read every refund of the order's payment from Stripe and store them. */
    public function syncAll(Order $order): void
    {
        if ($order->payment_intent_id === null || $order->stripe_account_id === null) {
            return;
        }

        foreach ($this->stripe->listRefunds((string) $order->stripe_account_id, (string) $order->payment_intent_id) as $refund) {
            $this->syncFromStripe($order, $refund);
        }
    }

    /**
     * After refunds changed: mark the order refunded when SUCCEEDED refunds
     * cover the whole payment, and return Gocha's fee where a refund did not.
     */
    public function settle(int $orderId): Order
    {
        $order = Order::query()->findOrFail($orderId);

        $succeeded = (int) OrderRefund::query()
            ->where('order_id', $order->id)
            ->where('status', RefundStatus::SUCCEEDED)
            ->sum('amount_minor');

        if ($order->paid_at !== null && $order->status !== OrderStatus::REFUNDED && $succeeded >= (int) $order->total_minor) {
            $order = $this->commerce->markOrderRefunded((int) $order->id, CommerceReason::REFUNDED);
            Log::info('gocha.payments.order_refunded', ['order_id' => $order->id]);
        }

        $this->trueUpFee((int) $order->id);

        return $order;
    }

    /**
     * Orders flagged for a refund that no live refund covers yet: run the
     * refund again. Every minute (with `gocha:orders-expire`) and in the daily
     * reconciliation, in case a queued job was lost.
     *
     * @return int orders looked at
     */
    public function sweep(int $limit = 200): int
    {
        if (config('payments.refunds_paused') || ! Payments::configured()) {
            return 0;
        }

        $resent = $this->resendUnsent($limit);

        $ids = Order::query()
            ->whereNotNull('paid_at')
            ->whereNotNull('refund_requested_at')
            ->whereNull('refunded_at')
            ->whereNotNull('payment_intent_id')
            ->whereNotNull('stripe_account_id')
            // Nothing sent, or sent and refused: a refund Stripe is working on is left alone.
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('order_refunds')
                ->whereColumn('order_refunds.order_id', 'orders.id')
                ->whereIn('order_refunds.status', [RefundStatus::PENDING, RefundStatus::REQUIRES_ACTION, RefundStatus::SUCCEEDED])
                ->where('order_refunds.source', RefundStatus::SOURCE_SYSTEM))
            // Refused too often: left to the daily reconciliation and a person.
            ->whereRaw(
                '(select count(*) from order_refunds r where r.order_id = orders.id and r.source = ? and r.status = ?) < ?',
                [RefundStatus::SOURCE_SYSTEM, RefundStatus::FAILED, (int) config('payments.refunds.max_failed_attempts')],
            )
            ->whereNotIn('id', $resent ?: [0])
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($ids as $id) {
            try {
                $this->refundRequested((int) $id);
            } catch (\Throwable $e) {
                Log::warning('gocha.payments.refund_retry_later', [
                    'order_id' => (int) $id,
                    'error' => $e instanceof StripeGatewayException ? $e->getMessage() : $e::class,
                ]);
            }
        }

        return count(array_unique([...$resent, ...$ids->all()]));
    }

    // ---- Inside ----------------------------------------------------------

    /**
     * Refund rows Stripe never answered (a retryable error, or the process
     * died between the insert and the call), owner's and automatic alike:
     * sent again with their own idempotency key. A row is left a minute so
     * the request that made it can finish first.
     *
     * @return list<int> order ids looked at
     */
    private function resendUnsent(int $limit): array
    {
        $rows = OrderRefund::query()
            ->where('status', RefundStatus::CREATED)
            ->whereNull('stripe_refund_id')
            ->whereIn('source', [RefundStatus::SOURCE_SYSTEM, RefundStatus::SOURCE_BUSINESS])
            ->where('created_at', '<', now()->subMinute())
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($rows as $row) {
            try {
                $this->resend($row);
            } catch (\Throwable $e) {
                Log::warning('gocha.payments.refund_retry_later', [
                    'order_id' => (int) $row->order_id,
                    'refund_seq' => (int) $row->seq,
                    'error' => $e instanceof StripeGatewayException ? $e->getMessage() : $e::class,
                ]);
            }
        }

        return array_values(array_unique($rows->pluck('order_id')->map(fn ($id) => (int) $id)->all()));
    }

    /**
     * Send (or send again) a row that has no Stripe refund yet. Stripe keeps
     * an idempotency key for 24 hours only, so a row older than an hour is
     * first looked for among the payment's refunds at Stripe (by its
     * `gocha_refund_seq` metadata): one Stripe already made is linked, not
     * made again.
     */
    private function resend(OrderRefund $row): OrderRefund
    {
        if ($row->created_at !== null && $row->created_at->lt(now()->subHour())) {
            $this->syncAll(Order::query()->findOrFail($row->order_id));
            $row->refresh();
        }
        if ($row->status !== RefundStatus::CREATED || $row->stripe_refund_id !== null) {
            return $row;
        }

        return $this->send($row);
    }

    /**
     * Ask Stripe for the refund of one row. A failure that may pass (network,
     * rate limit) is thrown and the row stays `created` for the next attempt
     * with the same key; a refusal marks the row failed.
     */
    private function send(OrderRefund $row): OrderRefund
    {
        $order = Order::query()->findOrFail($row->order_id);
        $params = [
            'payment_intent' => (string) $order->payment_intent_id,
            'amount' => (int) $row->amount_minor,
            'metadata' => ['order_id' => (string) $order->id, 'gocha_refund_seq' => (string) $row->seq],
        ];
        // Q9, from the order's own copy. Left out when the order carries no fee.
        if ((int) $order->fee_minor > 0) {
            $params['refund_application_fee'] = (bool) $row->refund_application_fee;
        }

        try {
            $refund = $this->stripe->createRefund(
                (string) $order->stripe_account_id,
                $params,
                'gocha:order:'.$order->id.':refund:'.$row->seq,
            );
        } catch (StripeGatewayException $e) {
            Log::warning('gocha.payments.refund_not_created', [
                'order_id' => $order->id,
                'refund_seq' => $row->seq,
                'error' => $e->getMessage(),
                'retryable' => $e->retryable,
            ]);
            if ($e->retryable) {
                throw $e;
            }

            $this->fail($row, $e->stripeCode ?? 'refused');
            $this->issues->record('refund_refused', 'order:'.$order->id.':refund:'.$row->seq, [
                'order_id' => (int) $order->id,
                'stripe_account_id' => $order->stripe_account_id,
            ], ['code' => $e->stripeCode, 'seq' => $row->seq]);

            return $row->refresh();
        }

        Log::info('gocha.payments.refund_created', [
            'order_id' => $order->id,
            'refund_seq' => $row->seq,
            'stripe_refund_id' => $refund['id'],
            'status' => $refund['status'],
        ]);

        $row = $this->syncFromStripe($order, $refund);
        $this->settle((int) $order->id);

        return $row;
    }

    private function fail(OrderRefund $row, string $reason): void
    {
        OrderRefund::query()
            ->whereKey($row->id)
            ->where('status', RefundStatus::CREATED)
            ->update(['status' => RefundStatus::FAILED, 'failure_reason' => substr($reason, 0, 64), 'updated_at' => now()]);
    }

    /**
     * A refund made outside Gocha's API cannot return Gocha's fee. When the
     * order's Q9 copy says the fee goes back, return what is missing: the
     * whole fee after a full refund, the proportional part (rounded down)
     * after a partial one. Never more than the fee Stripe still holds.
     *
     * Under the order lock (orders.md section 5, step 4), from reading the
     * succeeded refunds and the fee's `amount_refunded` to creating the fee
     * refund: two refund events settling at once would otherwise both read
     * the same `amount_refunded` and both send their difference. The second
     * now reads what the first returned. The key stays the cumulative target.
     */
    private function trueUpFee(int $orderId): void
    {
        $this->commerce->withLockedOrder($orderId, function (Order $order) {
            $rows = $this->lockedRows($order)->where('status', RefundStatus::SUCCEEDED);
            $succeededMinor = (int) $rows->sum('amount_minor');

            if (
                ! $order->fee_refundable
                || (int) $order->fee_minor <= 0
                || $succeededMinor <= 0
                || $order->stripe_account_id === null
                || ! $rows->contains(fn (OrderRefund $row) => ! $row->refund_application_fee)
            ) {
                return;
            }

            $feeId = $order->application_fee_id;
            if ($feeId === null && $order->charge_id !== null) {
                $feeId = $this->stripe->retrieveCharge((string) $order->stripe_account_id, (string) $order->charge_id)['application_fee'] ?? null;
                if ($feeId !== null) {
                    Order::query()->whereKey($order->id)->update(['application_fee_id' => $feeId]);
                }
            }
            if ($feeId === null) {
                return;
            }

            $fee = $this->stripe->retrieveApplicationFee((string) $feeId);
            $total = (int) $order->total_minor;
            $target = $succeededMinor >= $total
                ? (int) $fee['amount']
                : intdiv((int) $fee['amount'] * $succeededMinor, $total);
            $missing = min($target, (int) $fee['amount']) - (int) $fee['amount_refunded'];
            if ($missing <= 0) {
                return;
            }

            try {
                // Keyed by the cumulative target: a retry of the same state
                // sends the same request, and Stripe answers it once.
                $this->stripe->refundApplicationFee((string) $feeId, $missing, 'gocha:order:'.$order->id.':feerefund:'.$target);
            } catch (StripeGatewayException $e) {
                if ($e->retryable) {
                    throw $e;
                }
                $this->issues->record('fee_true_up_refused', 'order:'.$order->id.':target:'.$target, [
                    'order_id' => (int) $order->id,
                    'stripe_account_id' => $order->stripe_account_id,
                    'stripe_object_id' => (string) $feeId,
                ], ['code' => $e->stripeCode, 'missingMinor' => $missing]);

                return;
            }

            Log::info('gocha.payments.fee_trued_up', [
                'order_id' => $order->id,
                'application_fee_id' => $feeId,
                'amount_minor' => $missing,
            ]);
        });
    }

    /**
     * `$order` must be the locked row, `$rows` its refunds read under that lock.
     *
     * @param  Collection<int, OrderRefund>  $rows
     */
    private function newRow(Order $order, Collection $rows, int $amount, string $source, ?User $by, ?string $note): OrderRefund
    {
        return OrderRefund::query()->create([
            'order_id' => $order->id,
            'seq' => $this->nextSeq($rows),
            'amount_minor' => $amount,
            'currency' => $order->currency,
            'status' => RefundStatus::CREATED,
            'source' => $source,
            'refund_application_fee' => (bool) $order->fee_refundable && (int) $order->fee_minor > 0,
            'requested_by_user_id' => $by?->id,
            'note' => $note,
        ]);
    }

    /**
     * The order's refunds, read with a lock. Call only while holding the
     * order lock. A locking read on purpose: on MySQL a plain read here would
     * use the view taken before the order lock was granted and miss a refund
     * another request committed while this one waited (orders.md section 5).
     *
     * @return Collection<int, OrderRefund>
     */
    private function lockedRows(Order $order): Collection
    {
        return OrderRefund::query()->where('order_id', $order->id)->orderBy('seq')->lockForUpdate()->get();
    }

    /**
     * @param  Collection<int, OrderRefund>  $rows
     */
    private function nextSeq(Collection $rows): int
    {
        return (int) $rows->max('seq') + 1;
    }

    /**
     * Minor units already refunded or on their way back.
     *
     * @param  Collection<int, OrderRefund>  $rows
     */
    private function held(Collection $rows): int
    {
        return (int) $rows->whereIn('status', RefundStatus::holding())->sum('amount_minor');
    }
}
