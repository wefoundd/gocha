<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\BusinessListing;
use App\Models\BusinessStripeAccount;
use App\Models\Order;
use App\Services\Commerce\CommerceService;
use App\Support\BusinessListingStatus;
use App\Support\OrderStatus;
use Illuminate\Support\Facades\Log;

/**
 * The PaymentIntent of an order (3-14, design section 2). A direct charge:
 * created on the business's Stripe account with Gocha's fee as
 * `application_fee_amount`. One intent per order, made with the Stripe
 * idempotency key `gocha:order:{id}:pi`.
 *
 * Nothing here marks an order paid: only the verified webhook does
 * (StripeWebhookService). No card data reaches this server; the client secret
 * is returned to the paying customer and never logged or stored.
 */
class OrderPaymentService
{
    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly CommerceService $commerce,
        private readonly PaymentAccountService $accounts,
        private readonly PaidStep $paid,
    ) {}

    /**
     * What the payment sheet (3-15) needs to pay an order waiting for payment.
     *
     * @return array<string, mixed>
     *
     * @throws PaymentException
     */
    public function start(Order $order): array
    {
        $order = $order->fresh();

        if ($order->status !== OrderStatus::AWAITING_PAYMENT || (int) $order->total_minor <= 0) {
            throw new PaymentException('INVALID_TRANSITION', 'This order is not waiting for payment.', 409, ['status' => $order->status]);
        }
        if ($order->expires_at !== null && ! $order->expires_at->isFuture()) {
            throw new PaymentException('PAYMENT_WINDOW_PASSED', 'The time to pay for this order has passed.', 409, ['status' => $order->status]);
        }
        // A suspended business takes no new money (3-17, docs/design/admin.md
        // section 10.1): the unpaid order expires on its timer.
        $business = $order->business_listing_id === null ? null : BusinessListing::query()->find($order->business_listing_id);
        if (! $business || $business->status !== BusinessListingStatus::APPROVED) {
            throw new PaymentException('BUSINESS_UNAVAILABLE', 'This business is not taking orders.', 409, ['status' => $order->status]);
        }

        // The account was fixed when the order was created. It must still be
        // the business's account, and Stripe must still let it charge.
        $account = $order->stripe_account_id === null || $order->business_listing_id === null
            ? null
            : BusinessStripeAccount::query()->where('business_listing_id', $order->business_listing_id)->first();
        if (
            ! $account
            || $account->stripe_account_id !== $order->stripe_account_id
            || ! $account->canCharge()
            || Payments::minimumCharge((string) $order->currency) === null
        ) {
            throw PaymentException::unavailable();
        }

        try {
            $intent = $order->payment_intent_id !== null
                ? $this->stripe->retrievePaymentIntent((string) $order->stripe_account_id, (string) $order->payment_intent_id)
                : $this->create($order);
        } catch (StripeGatewayException $e) {
            Log::warning('gocha.payments.intent_failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            // Stripe will not charge on this account (any more): refresh what
            // we know, so the next order is refused at creation.
            if (! $e->retryable) {
                try {
                    $this->accounts->sync($account);
                } catch (\Throwable) {
                    // The refusal below is the answer either way.
                }

                throw PaymentException::unavailable();
            }

            throw PaymentException::provider();
        }

        if (in_array($intent['status'], ['succeeded', 'canceled'], true) || empty($intent['client_secret'])) {
            throw new PaymentException(
                'INVALID_TRANSITION',
                $intent['status'] === 'succeeded'
                    ? 'This order is already paid. It will update in a moment.'
                    : 'This order can no longer be paid.',
                409,
                ['status' => $order->status],
            );
        }

        return [
            'orderId' => $order->id,
            'clientSecret' => $intent['client_secret'],
            'publishableKey' => (string) config('payments.stripe.publishable_key'),
            'stripeAccountId' => (string) $order->stripe_account_id,
            'amountMinor' => (int) $order->total_minor,
            'currency' => (string) $order->currency,
            'merchantDisplayName' => (string) $order->business_name,
            'merchantCountryCode' => (string) $account->country,
            'livemode' => Payments::livemode(),
            'expiresAt' => $order->expires_at?->toIso8601String(),
        ];
    }

    /**
     * Create the intent and remember it. A second call (a retry, two taps at
     * once) sends the same idempotency key, so Stripe returns the same intent.
     *
     * @return array<string, mixed>
     */
    private function create(Order $order): array
    {
        $params = [
            'amount' => (int) $order->total_minor,
            'currency' => (string) $order->currency,
            'metadata' => [
                'order_id' => (string) $order->id,
                'business_listing_id' => (string) $order->business_listing_id,
                'env' => (string) app()->environment(),
            ],
        ];
        // Stripe wants the fee positive and below the amount; 0 is no fee.
        if ((int) $order->fee_minor > 0) {
            $params['application_fee_amount'] = (int) $order->fee_minor;
        }

        $intent = $this->stripe->createPaymentIntent(
            (string) $order->stripe_account_id,
            $params,
            'gocha:order:'.$order->id.':pi',
        );

        $attached = $this->commerce->attachPaymentIntent((int) $order->id, (string) $intent['id']);
        Log::info('gocha.payments.intent_created', ['order_id' => $order->id, 'payment_intent_id' => $attached]);

        // Another request attached a different intent first: use that one.
        return $attached === $intent['id']
            ? $intent
            : $this->stripe->retrievePaymentIntent((string) $order->stripe_account_id, $attached);
    }

    /**
     * An unpaid order closed: make its intent unpayable. Best effort; a
     * payment that slipped through is a late payment and is refunded.
     */
    public function cancelIntent(int $orderId): void
    {
        $order = Order::query()->find($orderId);
        if (
            ! $order
            || $order->paid_at !== null
            || $order->payment_intent_id === null
            || $order->stripe_account_id === null
            || ! Payments::configured()
        ) {
            return;
        }

        try {
            $this->stripe->cancelPaymentIntent((string) $order->stripe_account_id, (string) $order->payment_intent_id);
        } catch (StripeGatewayException $e) {
            // Already cancelled, or paid in that moment: the webhook decides.
            Log::notice('gocha.payments.intent_not_cancelled', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Asked by the expiry job before it expires an order (design section 2.6).
     * Cancels the order's intent first, so it cannot be paid after expiry.
     * False = do not expire now: a payment is in progress (3-D Secure,
     * `processing`) or has just succeeded and its webhook is on the way; the
     * order's window is pushed forward instead of racing the payment.
     *
     * Every extension is capped (`payments.max_extension_minutes` past the
     * payment window, counted from the intent's creation), the succeeded case
     * too. A succeeded intent still unpaid at the cap means its webhook was
     * lost or keeps failing: the paid step runs here, from the intent just
     * read from Stripe, exactly as the webhook replay would.
     */
    public function mayExpire(int $orderId): bool
    {
        $order = Order::query()->find($orderId);
        if (
            ! $order
            || $order->status !== OrderStatus::AWAITING_PAYMENT
            || $order->payment_intent_id === null
            || $order->stripe_account_id === null
            || ! Payments::configured()
        ) {
            return true;
        }

        $account = (string) $order->stripe_account_id;
        $extend = fn (): bool => ! $this->commerce->extendPaymentWindow((int) $order->id, (int) config('payments.extend_minutes'));

        try {
            $intent = $this->stripe->retrievePaymentIntent($account, (string) $order->payment_intent_id);

            if ($intent['status'] === 'canceled') {
                return true;
            }

            $cap = (int) config('orders.payment_window_minutes') + (int) config('payments.max_extension_minutes');
            $withinCap = now()->getTimestamp() < (int) $intent['created'] + $cap * 60;

            if ($intent['status'] === 'succeeded') {
                if ($withinCap) {
                    return $extend();
                }

                // The webhook never landed: record the payment now.
                $outcome = $this->paid->apply($order, $intent);
                Log::warning('gocha.payments.paid_by_expiry_check', ['order_id' => $order->id, 'outcome' => $outcome]);

                // Paid: nothing to expire. Refused (amount or currency is not
                // the order's, recorded for a person): it cannot become paid.
                return $order->fresh()->status === OrderStatus::AWAITING_PAYMENT;
            }

            $busy = in_array($intent['status'], ['processing', 'requires_action', 'requires_capture'], true);
            if ($busy && $withinCap) {
                return $extend();
            }

            $this->stripe->cancelPaymentIntent($account, (string) $order->payment_intent_id);

            return true;
        } catch (StripeGatewayException $e) {
            Log::notice('gocha.payments.expiry_check_failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            // Stripe would not cancel it (it is being paid), or did not
            // answer: leave the order for the next run rather than expire one
            // that may be paid. Not for ever: past the cap it expires, and a
            // payment that still arrives is refunded as a late payment.
            return $e->notFound()
                || $order->expires_at === null
                || now()->greaterThan($order->expires_at->copy()->addMinutes((int) config('payments.max_extension_minutes')));
        }
    }
}
