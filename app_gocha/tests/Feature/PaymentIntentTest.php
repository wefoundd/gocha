<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\Order;
use App\Models\User;
use App\Services\Payments\PlatformFeeSettings;
use App\Services\Payments\StripeGatewayException;
use App\Support\OrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CommerceFixtures;
use Tests\Support\PaymentFixtures;
use Tests\TestCase;

/**
 * POST /orders/{id}/payment (3-14, docs/design/payments-stripe.md section 2):
 * one PaymentIntent per order, a direct charge on the business's account with
 * Gocha's fee, and never a paid order.
 */
class PaymentIntentTest extends TestCase
{
    use CommerceFixtures;
    use PaymentFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $customer;

    private BusinessListing $shop;

    private string $acct;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enablePayments();
        $this->owner = User::factory()->create();
        $this->customer = User::factory()->create();
        $this->shop = $this->listing($this->owner);
        $this->acct = $this->connect($this->shop)->stripe_account_id;
    }

    private function placed(int $price = 1250): int
    {
        $item = $this->product($this->shop, ['price_minor' => $price]);

        return $this->placeOrder($this->customer, $this->shop, [['itemId' => $item->id, 'quantity' => 1]])
            ->assertCreated()->json('order.id');
    }

    private function start(int $orderId, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->customer)->postJson("/api/orders/{$orderId}/payment");
    }

    public function test_the_intent_is_a_direct_charge_with_the_fee_and_the_sheet_gets_what_it_needs(): void
    {
        $id = $this->placed();

        $payment = $this->start($id)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('payment');

        $created = $this->stripe->callsTo('createPaymentIntent');
        $this->assertCount(1, $created);
        // On the business's account (Stripe-Account), keyed by the order.
        $this->assertSame($this->acct, $created[0]['account']);
        $this->assertSame("gocha:order:{$id}:pi", $created[0]['key']);
        $this->assertSame(
            ['amount' => 1250, 'currency' => 'USD', 'application_fee_amount' => 13],
            array_intersect_key($created[0]['params'], array_flip(['amount', 'currency', 'application_fee_amount'])),
        );
        $this->assertSame((string) $id, $created[0]['params']['metadata']['order_id']);

        $order = Order::query()->findOrFail($id);
        $intent = $this->stripe->intents[$order->payment_intent_id];
        $this->assertSame([
            'orderId' => $id,
            'clientSecret' => $intent['client_secret'],
            'publishableKey' => 'pk_test_fake',
            'stripeAccountId' => $this->acct,
            'amountMinor' => 1250,
            'currency' => 'USD',
            'merchantDisplayName' => $this->shop->name,
            'merchantCountryCode' => 'US',
            'livemode' => false,
        ], array_diff_key($payment, ['expiresAt' => 1]));

        // Starting a payment never pays the order.
        $this->assertSame([OrderStatus::AWAITING_PAYMENT, null], [$order->status, $order->paid_at]);
        // The order payload never carries Stripe ids.
        $this->start($id)->assertOk();
        $body = $this->actingAs($this->customer)->getJson("/api/orders/{$id}")->assertOk()->getContent();
        $this->assertStringNotContainsString($order->payment_intent_id, $body);
        $this->assertStringNotContainsString($this->acct, $body);
    }

    public function test_starting_twice_gives_the_same_intent(): void
    {
        $id = $this->placed();

        $first = $this->start($id)->assertOk()->json('payment.clientSecret');
        $second = $this->start($id)->assertOk()->json('payment.clientSecret');

        $this->assertSame($first, $second);
        $this->assertCount(1, $this->stripe->callsTo('createPaymentIntent'));
        $this->assertCount(1, $this->stripe->intents);

        // The intent was made at Stripe but our request died before storing
        // it: the retry sends the same key and Stripe answers with the same intent.
        $intentId = Order::query()->findOrFail($id)->payment_intent_id;
        Order::query()->whereKey($id)->update(['payment_intent_id' => null]);
        $third = $this->start($id)->assertOk()->json('payment.clientSecret');

        $this->assertSame($first, $third);
        $this->assertCount(1, $this->stripe->intents);
        $this->assertSame($intentId, Order::query()->findOrFail($id)->payment_intent_id);
        $keys = array_column($this->stripe->callsTo('createPaymentIntent'), 'key');
        $this->assertSame(["gocha:order:{$id}:pi", "gocha:order:{$id}:pi"], $keys);
    }

    public function test_a_fee_of_zero_is_left_out(): void
    {
        app(PlatformFeeSettings::class)->change(0, null, null);
        $id = $this->placed();

        $this->start($id)->assertOk();

        $this->assertArrayNotHasKey('application_fee_amount', $this->stripe->callsTo('createPaymentIntent')[0]['params']);
    }

    public function test_only_the_customer_can_start_and_only_while_the_order_waits_for_payment(): void
    {
        $id = $this->placed();

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/orders/{$id}/payment")->assertUnauthorized();
        $this->start($id, $this->owner)->assertForbidden();
        $this->start($id, User::factory()->create())->assertForbidden();
        $this->assertSame([], $this->stripe->callsTo('createPaymentIntent'));

        // A draft is not payable yet.
        $item = $this->product($this->shop);
        $draft = $this->placeOrder($this->customer, $this->shop, [['itemId' => $item->id, 'quantity' => 1]], ['draft' => true])->json('order.id');
        $this->start($draft)->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');

        // Past its window.
        $this->travel(16)->minutes();
        $this->start($id)->assertStatus(409)->assertJsonPath('code', 'PAYMENT_WINDOW_PASSED');
        $this->travelBack();

        // Paid: there is nothing to start.
        $this->start($id)->assertOk();
        $this->payAtStripe(Order::query()->findOrFail($id));
        $this->start($id)->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION')->assertJsonPath('status', OrderStatus::PAID);

        // Cancelled.
        $other = $this->placed();
        $this->actingAs($this->customer)->postJson("/api/orders/{$other}/cancel")->assertOk();
        $this->start($other)->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');

        $this->assertCount(1, $this->stripe->callsTo('createPaymentIntent'));
    }

    public function test_the_business_must_still_be_able_to_charge_when_the_payment_starts(): void
    {
        $id = $this->placed();

        // We still think it can charge; Stripe refuses the intent.
        $this->stripe->setAccount($this->acct, ['charges_enabled' => false]);
        $this->start($id)->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
        // That refusal refreshed what we know, so new orders stop at creation.
        $item = $this->product($this->shop);
        $this->placeOrder($this->customer, $this->shop, [['itemId' => $item->id, 'quantity' => 1]])
            ->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
        // And the next start does not even ask Stripe.
        $calls = count($this->stripe->calls);
        $this->start($id)->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
        $this->assertCount($calls, $this->stripe->calls);
        $this->assertNull(Order::query()->findOrFail($id)->payment_intent_id);

        // Stripe down: try again, nothing stored.
        $this->stripe->activate($this->acct);
        app(\App\Services\Payments\PaymentAccountService::class)->syncByStripeId($this->acct);
        $this->stripe->failNext('createPaymentIntent', new StripeGatewayException('api_connection_error', null, true));
        $this->start($id)->assertStatus(502)->assertJsonPath('code', 'PAYMENT_PROVIDER_ERROR');
        $this->start($id)->assertOk();
    }

    public function test_closing_an_unpaid_order_cancels_its_intent(): void
    {
        $id = $this->placed();
        $this->start($id)->assertOk();
        $intentId = Order::query()->findOrFail($id)->payment_intent_id;

        $this->actingAs($this->customer)->postJson("/api/orders/{$id}/cancel")->assertOk();

        $this->assertSame('canceled', $this->stripe->intents[$intentId]['status']);
        // An order with no intent has nothing to cancel.
        $plain = $this->placed();
        $this->actingAs($this->customer)->postJson("/api/orders/{$plain}/cancel")->assertOk();
        $this->assertCount(1, $this->stripe->callsTo('cancelPaymentIntent'));
    }

    public function test_expiry_cancels_the_intent_first_and_waits_for_a_payment_in_progress(): void
    {
        $idle = $this->placed();
        $busy = $this->placed();
        $done = $this->placed();
        foreach ([$idle, $busy, $done] as $id) {
            $this->start($id)->assertOk();
        }
        $intent = fn (int $id) => Order::query()->findOrFail($id)->payment_intent_id;
        $status = fn (int $id) => Order::query()->findOrFail($id)->status;

        // At the deadline: one untouched, one in 3-D Secure, one just paid (its webhook is on the way).
        $this->stripe->intents[$intent($busy)]['status'] = 'requires_action';
        $this->stripe->succeed($intent($done));
        $this->travel(16)->minutes();
        $this->artisan('gocha:orders-expire')->assertSuccessful();

        $this->assertSame([OrderStatus::EXPIRED, 'canceled'], [$status($idle), $this->stripe->intents[$intent($idle)]['status']]);
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $status($busy));
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $status($done));
        $this->assertTrue(Order::query()->findOrFail($busy)->expires_at->isFuture(), 'The window was pushed forward');

        // The webhook lands: paid, not expired.
        $this->connectEvent('payment_intent.succeeded', $intent($done), $this->acct)->assertOk();
        $this->assertSame(OrderStatus::PAID, $status($done));

        // The customer never finishes 3-D Secure: the waiting ends at the cap.
        $this->travel(40)->minutes();
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertSame([OrderStatus::EXPIRED, 'canceled'], [$status($busy), $this->stripe->intents[$intent($busy)]['status']]);
        $this->assertSame(OrderStatus::PAID, $status($done));
    }

    public function test_a_succeeded_payment_whose_webhook_never_comes_is_recorded_at_the_cap(): void
    {
        $id = $this->placed();
        $this->start($id)->assertOk();
        $order = Order::query()->findOrFail($id);
        $this->stripe->succeed($order->payment_intent_id);
        $status = fn () => Order::query()->findOrFail($id)->status;

        // Inside the cap (15 + 30 minutes after the intent): the window moves, the webhook may still come.
        $this->travel(16)->minutes();
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $status());
        $this->travel(10)->minutes();
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $status());

        // Past the cap it is not extended again: the paid step runs from the intent Stripe returns.
        $this->travel(20)->minutes();
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertSame(OrderStatus::PAID, $status());
        $this->assertNotNull(Order::query()->findOrFail($id)->charge_id);
        $this->assertSame([], $this->stripe->callsTo('cancelPaymentIntent'));

        // And the late webhook changes nothing more.
        $this->connectEvent('payment_intent.succeeded', $order->payment_intent_id, $this->acct)->assertOk();
        $this->assertSame(1, \App\Models\CommerceTransition::query()->where('subject_id', $id)->where('to_status', OrderStatus::PAID)->count());
    }

    public function test_the_client_secret_is_never_logged(): void
    {
        $log = $this->captureLogs();
        $id = $this->placed();

        $secret = $this->start($id)->assertOk()->json('payment.clientSecret');
        $this->payAtStripe(Order::query()->findOrFail($id));

        $all = implode("
", $log->getArrayCopy());
        $this->assertStringContainsString('gocha.payments.intent_created', $all);
        $this->assertStringNotContainsString($secret, $all);
        $this->assertStringNotContainsString('_secret_', $all);
        $this->assertStringNotContainsString('sk_test_fake', $all);
    }
}
