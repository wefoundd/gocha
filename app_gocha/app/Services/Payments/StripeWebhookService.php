<?php

namespace App\Services\Payments;

use App\Exceptions\OrderException;
use App\Models\BusinessStripeAccount;
use App\Models\CommerceTransition;
use App\Models\Order;
use App\Models\OrderDispute;
use App\Models\OrderRefund;
use App\Models\StripeEvent;
use App\Models\StripePayout;
use App\Services\Commerce\CommerceService;
use App\Support\CommerceReason;
use App\Support\OrderStatus;
use App\Support\RefundStatus;
use App\Support\StripeEventStatus as S;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Throwable;
use UnexpectedValueException;

/**
 * Stripe webhooks (3-14, design section 3). The only thing that marks an
 * order paid or refunded.
 *
 *  1. Signature first, over the raw body, with the endpoint's own secret. A
 *     bad signature is refused and nothing is stored.
 *  2. The event is stored by its id before anything else; a second delivery
 *     of a handled event does nothing.
 *  3. Handlers never act on the event body. They take the object id and read
 *     the object again from Stripe, so an old or re-ordered event can only
 *     ever write Stripe's current state. Each handler first brings the order
 *     up to what the object proves (a refund proves a payment).
 *  4. A handler that throws leaves the event `failed` and answers 500, so
 *     Stripe delivers it again.
 *
 * No payload is kept or logged: ids, types and codes only.
 */
class StripeWebhookService
{
    /** A claim older than this is a handler that died; the next delivery takes over. */
    private const STALE_CLAIM_MINUTES = 5;

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly CommerceService $commerce,
        private readonly PaymentAccountService $accounts,
        private readonly RefundService $refunds,
        private readonly LedgerService $ledger,
        private readonly PaymentIssues $issues,
    ) {}

    /**
     * @param  string  $scope  StripeEventStatus::SCOPE_CONNECT or SCOPE_PLATFORM
     * @return array{0: int, 1: array<string, mixed>} HTTP status and body
     */
    public function receive(string $scope, string $payload, ?string $signature): array
    {
        $secret = (string) config('payments.stripe.webhook_secret_'.$scope);

        try {
            if ($secret === '') {
                throw new UnexpectedValueException('not_configured');
            }
            $event = Webhook::constructEvent(
                $payload,
                (string) $signature,
                $secret,
                (int) config('payments.stripe.webhook_tolerance_seconds', 300),
            );
        } catch (SignatureVerificationException|UnexpectedValueException $e) {
            Log::warning('gocha.payments.webhook_rejected', [
                'scope' => $scope,
                'reason' => $e instanceof SignatureVerificationException ? 'signature' : 'payload',
            ]);

            return [400, ['code' => 'WEBHOOK_SIGNATURE_INVALID', 'message' => 'The webhook signature is missing or wrong.']];
        }

        $eventId = is_string($event->id ?? null) ? $event->id : '';
        $type = is_string($event->type ?? null) ? $event->type : '';
        if ($eventId === '' || $type === '' || strlen($eventId) > 128 || strlen($type) > 96) {
            return [400, ['code' => 'WEBHOOK_INVALID', 'message' => 'The event is not usable.']];
        }

        $row = $this->store($scope, $event, $eventId, $type);
        if (in_array($row->status, [S::PROCESSED, S::IGNORED], true) || ! $this->claim($row)) {
            return [200, ['received' => true, 'duplicate' => true]];
        }

        try {
            [$status, $outcome] = $this->handle($row->refresh());
        } catch (Throwable $e) {
            $error = $e instanceof StripeGatewayException
                ? $e->getMessage()
                : ($e instanceof OrderException ? 'order:'.$e->errorCode : 'exception:'.class_basename($e));
            StripeEvent::query()->whereKey($row->id)->update([
                'status' => S::FAILED,
                'last_error' => substr($error, 0, 191),
                'updated_at' => now(),
            ]);
            Log::error('gocha.payments.webhook_failed', [
                'event_id' => $eventId,
                'type' => $type,
                'error' => $error,
            ]);
            if (! $e instanceof StripeGatewayException && ! $e instanceof OrderException) {
                report($e);
            }

            // Stripe delivers it again.
            return [500, ['code' => 'WEBHOOK_FAILED', 'message' => 'The event could not be handled yet.']];
        }

        StripeEvent::query()->whereKey($row->id)->update([
            'status' => $status,
            'outcome' => substr($outcome, 0, 64),
            'last_error' => null,
            'processed_at' => now(),
            'updated_at' => now(),
        ]);
        Log::info('gocha.payments.webhook', ['event_id' => $eventId, 'type' => $type, 'status' => $status, 'outcome' => $outcome]);

        return [200, ['received' => true]];
    }

    /** Insert the event by id, or return the row a previous delivery made. */
    private function store(string $scope, object $event, string $eventId, string $type): StripeEvent
    {
        $account = $event->account ?? null;
        $objectId = $event->data->object->id ?? null;
        $created = $event->created ?? null;

        try {
            return StripeEvent::query()->create([
                'event_id' => $eventId,
                'scope' => $scope,
                'type' => $type,
                'stripe_account_id' => is_string($account) ? substr($account, 0, 64) : null,
                'object_id' => is_string($objectId) ? substr($objectId, 0, 128) : null,
                'livemode' => (bool) ($event->livemode ?? false),
                'status' => S::RECEIVED,
                'stripe_created_at' => is_int($created) ? CarbonImmutable::createFromTimestampUTC($created) : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            return StripeEvent::query()->where('event_id', $eventId)->firstOrFail();
        }
    }

    /**
     * Take the event for this request. One atomic update: of two deliveries
     * arriving together, only one handles it.
     */
    private function claim(StripeEvent $row): bool
    {
        return StripeEvent::query()
            ->whereKey($row->id)
            ->where(fn ($query) => $query
                ->whereIn('status', [S::RECEIVED, S::FAILED])
                ->orWhere(fn ($stale) => $stale
                    ->where('status', S::PROCESSING)
                    ->where('claimed_at', '<', now()->subMinutes(self::STALE_CLAIM_MINUTES))))
            ->update([
                'status' => S::PROCESSING,
                'claimed_at' => now(),
                'attempts' => $row->attempts + 1,
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * @return array{0: string, 1: string} the event's final status and a short outcome code
     */
    private function handle(StripeEvent $event): array
    {
        // A live endpoint also receives test-mode events (design 3.1).
        if ($event->livemode !== Payments::livemode()) {
            return [S::IGNORED, 'wrong_mode'];
        }
        if ($event->object_id === null) {
            return [S::IGNORED, 'no_object'];
        }

        try {
            return $event->scope === S::SCOPE_CONNECT
                ? $this->handleConnect($event)
                : $this->handlePlatform($event);
        } catch (StripeGatewayException $e) {
            // The object is not there for us to read: another environment's,
            // or an account that removed Gocha. Nothing to do, now or later.
            if ($e->notFound()) {
                return [S::IGNORED, 'object_missing'];
            }
            if ($e->accessRevoked() && $event->stripe_account_id !== null) {
                if ($account = BusinessStripeAccount::query()->where('stripe_account_id', $event->stripe_account_id)->first()) {
                    $this->accounts->markDisconnected($account);
                }

                return [S::IGNORED, 'no_access'];
            }

            throw $e;
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function handleConnect(StripeEvent $event): array
    {
        $account = $event->stripe_account_id;
        if ($account === null) {
            return [S::IGNORED, 'no_account'];
        }
        $id = (string) $event->object_id;

        return match (true) {
            $event->type === 'payment_intent.succeeded' => $this->paymentSucceeded($account, $id),
            $event->type === 'payment_intent.payment_failed' => $this->paymentFailed($account, $id),
            $event->type === 'payment_intent.canceled' => [S::PROCESSED, 'recorded'],
            $event->type === 'charge.refunded' => $this->chargeRefunded($account, $id),
            in_array($event->type, ['refund.created', 'refund.updated', 'refund.failed'], true) => $this->refundChanged($account, $id),
            str_starts_with($event->type, 'charge.dispute.') => $this->disputeChanged($account, $id),
            $event->type === 'account.updated',
            $event->type === 'account.application.deauthorized' => $this->accountChanged($account),
            str_starts_with($event->type, 'payout.') => $this->payoutChanged($account, $id),
            default => [S::IGNORED, 'unhandled_type'],
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function handlePlatform(StripeEvent $event): array
    {
        return in_array($event->type, ['application_fee.created', 'application_fee.refunded'], true)
            ? $this->applicationFeeChanged((string) $event->object_id)
            : [S::IGNORED, 'unhandled_type'];
    }

    // ---- Payments ---------------------------------------------------------

    /**
     * @return array{0: string, 1: string}
     */
    private function paymentSucceeded(string $account, string $intentId): array
    {
        $order = $this->orderForIntent($account, $intentId);
        if (! $order) {
            return [S::IGNORED, 'unknown_order'];
        }

        $intent = $this->stripe->retrievePaymentIntent($account, $intentId);
        if ($intent['status'] !== 'succeeded') {
            return [S::IGNORED, 'not_succeeded'];
        }

        return [S::PROCESSED, $this->applyPaid($order, $intent)];
    }

    /**
     * The paid step: `markOrderPaid` with what Stripe received. It refuses an
     * amount or currency that is not the order's; that is recorded for a
     * person and the order stays unpaid. Safe to repeat.
     *
     * @param  array<string, mixed>  $intent  a succeeded intent read from Stripe
     */
    private function applyPaid(Order $order, array $intent): string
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

    /**
     * @return array{0: string, 1: string}
     */
    private function paymentFailed(string $account, string $intentId): array
    {
        $order = $this->orderForIntent($account, $intentId);
        if (! $order) {
            return [S::IGNORED, 'unknown_order'];
        }

        $intent = $this->stripe->retrievePaymentIntent($account, $intentId);
        $code = $intent['last_payment_error_code'] ?? null;
        // The customer may try again on the same intent until the order expires.
        if ($intent['status'] !== 'succeeded' && is_string($code)) {
            Order::query()->whereKey($order->id)->whereNull('paid_at')->update(['last_payment_error' => substr($code, 0, 64)]);
        }

        return [S::PROCESSED, 'payment_failed'];
    }

    // ---- Refunds ----------------------------------------------------------

    /**
     * @return array{0: string, 1: string}
     */
    private function refundChanged(string $account, string $refundId): array
    {
        $refund = $this->stripe->retrieveRefund($account, $refundId);
        $order = $refund['payment_intent'] ? $this->orderForIntent($account, (string) $refund['payment_intent']) : null;
        if (! $order) {
            return [S::IGNORED, 'unknown_order'];
        }

        $this->bringUpToPaid($order, $account);
        $row = $this->refunds->syncFromStripe($order, $refund);

        return [S::PROCESSED, $this->settled($order, 'refund_'.$row->status)];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function chargeRefunded(string $account, string $chargeId): array
    {
        $charge = $this->stripe->retrieveCharge($account, $chargeId);
        $order = $charge['payment_intent'] ? $this->orderForIntent($account, (string) $charge['payment_intent']) : null;
        if (! $order) {
            return [S::IGNORED, 'unknown_order'];
        }

        $this->bringUpToPaid($order, $account);
        $this->refunds->syncAll($order);

        return [S::PROCESSED, $this->settled($order, 'refunds_synced')];
    }

    private function settled(Order $order, string $otherwise): string
    {
        return $this->refunds->settle((int) $order->id)->status === OrderStatus::REFUNDED ? 'order_refunded' : $otherwise;
    }

    /**
     * A refund or a dispute proves there was a payment. If its event has not
     * been handled yet (events arrive in any order), run the paid step first.
     */
    private function bringUpToPaid(Order $order, string $account): void
    {
        if ($order->paid_at !== null || $order->payment_intent_id === null) {
            return;
        }

        $intent = $this->stripe->retrievePaymentIntent($account, (string) $order->payment_intent_id);
        if ($intent['status'] === 'succeeded') {
            $this->applyPaid($order, $intent);
        }
    }

    // ---- Disputes ---------------------------------------------------------

    /**
     * Recorded; the business answers it in its Stripe Dashboard. A dispute
     * that is lost for the whole payment is a refund the bank made: the order
     * becomes `refunded` with reason `dispute_lost`.
     *
     * @return array{0: string, 1: string}
     */
    private function disputeChanged(string $account, string $disputeId): array
    {
        $dispute = $this->stripe->retrieveDispute($account, $disputeId);
        $order = $dispute['payment_intent'] ? $this->orderForIntent($account, (string) $dispute['payment_intent']) : null;
        if (! $order) {
            return [S::IGNORED, 'unknown_order'];
        }

        $this->bringUpToPaid($order, $account);

        $withdrawn = collect($dispute['balance_transactions'])->where('amount', '<', 0)->min('created');
        $reinstated = collect($dispute['balance_transactions'])->where('amount', '>', 0)->min('created');
        $closed = in_array($dispute['status'], ['won', 'lost', 'warning_closed'], true);
        $time = fn ($seconds) => $seconds ? CarbonImmutable::createFromTimestampUTC((int) $seconds) : null;

        // Under the order lock, so two events for one dispute make one row.
        $this->commerce->withLockedOrder((int) $order->id, function (Order $locked) use ($dispute, $account, $withdrawn, $reinstated, $closed, $time) {
            $row = OrderDispute::query()->where('stripe_dispute_id', $dispute['id'])->lockForUpdate()->first()
                ?? new OrderDispute(['order_id' => $locked->id, 'stripe_dispute_id' => $dispute['id']]);

            $row->fill([
                'stripe_account_id' => $account,
                'charge_id' => $dispute['charge'],
                'amount_minor' => (int) $dispute['amount'],
                'currency' => (string) $dispute['currency'],
                'reason' => isset($dispute['reason']) ? substr((string) $dispute['reason'], 0, 64) : null,
                'status' => substr((string) $dispute['status'], 0, 32),
                'evidence_due_by' => $time($dispute['evidence_due_by'] ?? null),
                'funds_withdrawn_at' => $time($withdrawn),
                'funds_reinstated_at' => $time($reinstated),
                'closed_at' => $closed ? ($row->closed_at ?? now()) : null,
            ])->save();
        });

        foreach ($dispute['balance_transactions'] as $bt) {
            $this->ledger->record($bt, $account, $order);
        }

        Log::warning('gocha.payments.dispute', [
            'order_id' => $order->id,
            'stripe_dispute_id' => $dispute['id'],
            'status' => $dispute['status'],
        ]);

        if ($dispute['status'] === 'lost') {
            $order = $order->fresh();
            $refunded = (int) OrderRefund::query()
                ->where('order_id', $order->id)
                ->where('status', RefundStatus::SUCCEEDED)
                ->sum('amount_minor');

            if ($order->paid_at !== null && (int) $dispute['amount'] + $refunded >= (int) $order->total_minor) {
                $this->commerce->markOrderRefunded((int) $order->id, CommerceReason::DISPUTE_LOST);

                return [S::PROCESSED, 'dispute_lost'];
            }
        }

        return [S::PROCESSED, 'dispute_'.$dispute['status']];
    }

    // ---- Accounts and payouts ----------------------------------------------

    /**
     * `account.updated`, and the business removing Gocha in its dashboard.
     * Either way the account is read again: Stripe's answer now (including
     * "you no longer have access") is the state, whatever order events came in.
     *
     * @return array{0: string, 1: string}
     */
    private function accountChanged(string $account): array
    {
        $row = $this->accounts->syncByStripeId($account);

        return $row ? [S::PROCESSED, 'account_'.$row->status()] : [S::IGNORED, 'unknown_account'];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function payoutChanged(string $account, string $payoutId): array
    {
        $row = BusinessStripeAccount::query()->where('stripe_account_id', $account)->first();
        if (! $row) {
            return [S::IGNORED, 'unknown_account'];
        }

        $payout = $this->stripe->retrievePayout($account, $payoutId);
        StripePayout::query()->updateOrCreate(['stripe_payout_id' => $payout['id']], [
            'business_listing_id' => $row->business_listing_id,
            'stripe_account_id' => $account,
            'amount_minor' => (int) $payout['amount'],
            'currency' => (string) $payout['currency'],
            'status' => substr((string) $payout['status'], 0, 24),
            'arrival_date' => $payout['arrival_date'] ? CarbonImmutable::createFromTimestampUTC((int) $payout['arrival_date']) : null,
            'failure_code' => isset($payout['failure_code']) ? substr((string) $payout['failure_code'], 0, 64) : null,
            'stripe_created_at' => $payout['created'] ? CarbonImmutable::createFromTimestampUTC((int) $payout['created']) : null,
        ]);

        if ($payout['status'] === 'failed') {
            Log::warning('gocha.payments.payout_failed', [
                'stripe_account_id' => $account,
                'stripe_payout_id' => $payout['id'],
                'code' => $payout['failure_code'] ?? null,
            ]);
        }

        return [S::PROCESSED, 'payout_'.$payout['status']];
    }

    /**
     * Gocha's fee on a sale, on the platform account: remember its id, check
     * it is the fee the order carries, and fill the ledger's fee line (the fee
     * is created a moment after the charge).
     *
     * @return array{0: string, 1: string}
     */
    private function applicationFeeChanged(string $feeId): array
    {
        $fee = $this->stripe->retrieveApplicationFee($feeId);
        if (! $fee['account'] || ! $fee['charge']) {
            return [S::IGNORED, 'no_charge'];
        }

        $charge = $this->stripe->retrieveCharge((string) $fee['account'], (string) $fee['charge']);
        $order = $charge['payment_intent'] ? $this->orderForIntent((string) $fee['account'], (string) $charge['payment_intent']) : null;
        if (! $order) {
            return [S::IGNORED, 'unknown_order'];
        }

        Order::query()->whereKey($order->id)->update(['application_fee_id' => $fee['id'], 'charge_id' => $charge['id']]);

        if ((int) $fee['amount'] !== (int) $order->fee_minor) {
            $this->issues->record('application_fee_mismatch', 'fee:'.$fee['id'], [
                'order_id' => (int) $order->id,
                'stripe_account_id' => (string) $fee['account'],
                'stripe_object_id' => (string) $fee['id'],
            ], ['expectedMinor' => (int) $order->fee_minor, 'actualMinor' => (int) $fee['amount']]);
        }

        if (is_array($charge['balance_transaction'] ?? null)) {
            $this->ledger->record($charge['balance_transaction'], (string) $fee['account'], $order);
        }

        return [S::PROCESSED, 'fee_recorded'];
    }

    /**
     * The order this intent pays: the one that stored the intent id when it
     * was created, on the same Stripe account. Metadata is not trusted for
     * this (a business can edit it in its dashboard).
     */
    private function orderForIntent(string $account, string $intentId): ?Order
    {
        $order = Order::query()->where('payment_intent_id', $intentId)->first();

        return $order && $order->stripe_account_id === $account ? $order : null;
    }
}
