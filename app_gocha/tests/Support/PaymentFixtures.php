<?php

namespace Tests\Support;

use App\Models\BusinessListing;
use App\Models\BusinessStripeAccount;
use App\Models\CatalogItem;
use App\Models\Order;
use App\Models\StripeEvent;
use App\Models\User;
use App\Services\Payments\PaymentAccountService;
use App\Services\Payments\StripeGateway;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Stripe\WebhookSignature;

/**
 * Shared set-up for the payment tests (3-14). Payments on, fake keys, and
 * FakeStripeGateway bound in place of Stripe: nothing touches the network.
 */
trait PaymentFixtures
{
    protected FakeStripeGateway $stripe;

    protected function enablePayments(): void
    {
        config([
            'orders.payments_enabled' => true,
            'payments.stripe.secret_key' => 'sk_test_fake',
            'payments.stripe.publishable_key' => 'pk_test_fake',
            'payments.stripe.webhook_secret_connect' => 'whsec_connect_fake',
            'payments.stripe.webhook_secret_platform' => 'whsec_platform_fake',
            'orders.create_per_minute' => 1000,
            'orders.max_open_unpaid_per_customer' => 1000,
            'payments.start_per_minute' => 1000,
        ]);

        $this->stripe = new FakeStripeGateway();
        $this->app->instance(StripeGateway::class, $this->stripe);
    }

    /** A business whose Stripe account is set up and may charge. */
    protected function connect(BusinessListing $listing): BusinessStripeAccount
    {
        $accounts = app(PaymentAccountService::class);
        $account = $accounts->ensureAccount($listing);
        $this->stripe->activate($account->stripe_account_id);

        return $accounts->sync($account);
    }

    /** Place an order and start its payment: the order waits for the customer's card. */
    protected function orderWithIntent(User $customer, BusinessListing $listing, CatalogItem $item, int $quantity = 1): Order
    {
        $id = $this->placeOrder($customer, $listing, [['itemId' => $item->id, 'quantity' => $quantity]])
            ->assertCreated()->json('order.id');
        $this->actingAs($customer)->postJson("/api/orders/{$id}/payment")->assertOk();

        return Order::query()->findOrFail($id);
    }

    /** The customer pays in the sheet and Stripe tells us. */
    protected function payAtStripe(Order $order): Order
    {
        $this->stripe->succeed($order->payment_intent_id);
        $this->connectEvent('payment_intent.succeeded', $order->payment_intent_id, $order->stripe_account_id)->assertOk();

        return $order->fresh();
    }

    /**
     * Deliver a signed event to the connected-accounts endpoint.
     *
     * @param  array<string, mixed>  $overrides  top-level event fields (`id`, `livemode`, ...)
     */
    protected function connectEvent(string $type, string $objectId, ?string $account, array $overrides = []): TestResponse
    {
        return $this->deliver('connect', 'whsec_connect_fake', array_merge([
            'id' => 'evt_'.Str::random(16),
            'object' => 'event',
            'type' => $type,
            'livemode' => false,
            'created' => now()->getTimestamp(),
            'account' => $account,
            // Deliberately wrong amounts: handlers must read Stripe, not this.
            'data' => ['object' => ['id' => $objectId, 'amount' => 1, 'amount_received' => 1, 'status' => 'succeeded']],
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function platformEvent(string $type, string $objectId, array $overrides = []): TestResponse
    {
        return $this->deliver('platform', 'whsec_platform_fake', array_merge([
            'id' => 'evt_'.Str::random(16),
            'object' => 'event',
            'type' => $type,
            'livemode' => false,
            'created' => now()->getTimestamp(),
            'data' => ['object' => ['id' => $objectId]],
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function deliver(string $scope, string $secret, array $event, ?string $signature = null): TestResponse
    {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        // Real clock: the SDK checks the signature's age against time().
        $signature ??= WebhookSignature::generateSignatureHeader($payload, $secret, time());

        return $this->call('POST', '/api/webhooks/stripe/'.$scope, [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload);
    }

    /**
     * Everything logged from now on, as one JSON line per entry (message and
     * context), to assert that no secret or card detail reaches the log.
     *
     * @return \ArrayObject<int, string>
     */
    protected function captureLogs(): \ArrayObject
    {
        $lines = new \ArrayObject();
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Log\Events\MessageLogged::class,
            fn ($logged) => $lines->append(json_encode([$logged->level, $logged->message, $logged->context])),
        );

        return $lines;
    }

    protected function lastEvent(): StripeEvent
    {
        return StripeEvent::query()->orderByDesc('id')->firstOrFail();
    }
}
