<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\Order;
use App\Models\PlatformFeeSetting;
use App\Models\User;
use App\Services\Payments\Payments;
use App\Services\Payments\PlatformFeeSettings;
use App\Support\CatalogCurrency;
use App\Support\OrderStatus;
use App\Support\PlatformFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActsAsAdmin;
use Tests\Support\CommerceFixtures;
use Tests\Support\PaymentFixtures;
use Tests\TestCase;

/**
 * Gocha's fee and the gates on a paid order (3-14, docs/design/payments-stripe.md
 * sections 1.4, 2.3 to 2.5): the maths, the snapshot on the order, the
 * history, the minimum charge, `charges_enabled`, and the kill switch.
 */
class PaymentFeeTest extends TestCase
{
    use ActsAsAdmin;
    use CommerceFixtures;
    use PaymentFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $customer;

    private BusinessListing $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->customer = User::factory()->create();
        $this->shop = $this->listing($this->owner);
    }

    public function test_the_fee_is_basis_points_rounded_half_up_and_always_below_the_total(): void
    {
        $cases = [
            // total, bps, fee
            [2000, 100, 20],
            [1249, 100, 12],       // 12.49 -> 0.1249 -> 0.12
            [1250, 100, 13],       // 12.50 -> 0.125  -> 0.13 (half goes up)
            [1251, 100, 13],
            [50, 100, 1],          // 0.50 -> 0.005 -> 0.01
            [49, 100, 0],          // 0.0049 -> 0
            [149, 100, 1],
            [150, 100, 2],
            [99_999_999, 100, 1_000_000],
            [1250, 250, 31],       // 2.5%: 31.25 -> 31
            [1260, 250, 32],       // 31.5 -> 32
            [1000, 1000, 100],     // the 10% cap
            [1000, 0, 0],          // no fee
            [0, 100, 0],           // nothing to pay
            // Zero-decimal (JPY): the same formula on whole yen.
            [500, 100, 5],
            [50, 100, 1],
            [149, 100, 1],
            [150, 100, 2],
            // The clamp: Stripe wants the fee below the charge.
            [1, 10_000, 0],
            [2, 10_000, 1],
            [100, 10_000, 99],
        ];

        foreach ($cases as [$total, $bps, $fee]) {
            $this->assertSame($fee, PlatformFee::forTotal($total, $bps), "total {$total} at {$bps} bps");
            $this->assertTrue($total === 0 || PlatformFee::forTotal($total, $bps) < $total);
        }
    }

    public function test_every_catalog_currency_has_a_stripe_rule_and_only_usable_ones_can_be_charged(): void
    {
        foreach (CatalogCurrency::codes() as $code) {
            $rule = config('payments.currencies.'.$code);
            $this->assertIsArray($rule, "No Stripe rule for {$code}");
            $this->assertContains($rule['stripe'], ['two_decimal', 'zero_decimal', 'blocked']);
            // A rule that disagrees with the catalog's decimals would charge 100 times too much or too little.
            if ($rule['stripe'] !== 'blocked') {
                $this->assertSame(CatalogCurrency::decimals($code), $rule['stripe'] === 'zero_decimal' ? 0 : 2, $code);
            }
        }

        $this->assertSame(50, Payments::minimumCharge('USD'));
        $this->assertNull(Payments::minimumCharge('EUR'), 'Not enabled at launch');

        config(['payments.enabled_currencies' => ['USD', 'JPY', 'ISK', 'SEK', 'XXX']]);
        $this->assertSame(50, Payments::minimumCharge('jpy'));
        $this->assertNull(Payments::minimumCharge('ISK'), 'Blocked: zero-decimal here, two-decimal at Stripe');
        $this->assertNull(Payments::minimumCharge('SEK'), 'No minimum on file');
        $this->assertNull(Payments::minimumCharge('XXX'));
    }

    public function test_with_payments_off_nothing_is_gated_and_no_fee_is_stamped(): void
    {
        $this->assertFalse(config('orders.payments_enabled'), 'The switch is off by default');
        $this->getJson('/api/meta')->assertOk()->assertJsonPath('payments.enabled', false);

        $pizza = $this->product($this->shop);
        $id = $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]])
            ->assertCreated()->assertJsonPath('order.payable', false)->json('order.id');

        $order = Order::query()->findOrFail($id);
        $this->assertSame([null, null, null, null], [$order->fee_bps, $order->fee_minor, $order->fee_refundable, $order->stripe_account_id]);

        // Every payment and onboarding route does not exist.
        $this->actingAs($this->customer)->postJson("/api/orders/{$id}/payment")->assertNotFound();
        foreach ([['get', 'payments'], ['get', 'payments/payouts'], ['post', 'payments/account'], ['post', 'payments/onboarding-link']] as [$method, $path]) {
            $this->actingAs($this->owner)->json($method, "/api/businesses/mine/{$this->shop->id}/{$path}")->assertNotFound();
        }
        $this->getJson("/api/businesses/{$this->shop->slug}")->assertOk()->assertJsonPath('listing.acceptsPayments', false);

        $this->enablePayments();
        $this->getJson('/api/meta')->assertOk()->assertJsonPath('payments.enabled', true);
        // The order made while payments were off has no Stripe account to charge.
        $this->actingAs($this->customer)->postJson("/api/orders/{$id}/payment")
            ->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
        $this->assertSame([], $this->stripe->calls);
    }

    public function test_a_business_cannot_take_paid_orders_until_stripe_lets_it_charge(): void
    {
        $this->enablePayments();
        $pizza = $this->product($this->shop, ['stock' => 5]);
        $free = $this->product($this->shop, ['name' => 'Sample', 'price_minor' => 0]);
        $order = fn (int $itemId) => $this->placeOrder($this->customer, $this->shop, [['itemId' => $itemId, 'quantity' => 1]]);

        // No Stripe account at all.
        $order($pizza->id)->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
        $this->assertSame(5, $this->stock($pizza), 'A refused order takes no stock');
        $this->getJson("/api/businesses/{$this->shop->slug}")->assertJsonPath('listing.acceptsPayments', false);

        // Free orders never needed one.
        $order($free->id)->assertCreated()->assertJsonPath('order.status', OrderStatus::PAID);

        // An account that has not finished onboarding.
        $account = app(\App\Services\Payments\PaymentAccountService::class)->ensureAccount($this->shop);
        $order($pizza->id)->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');

        // Stripe says it can charge.
        $this->connect($this->shop);
        $this->getJson("/api/businesses/{$this->shop->slug}")->assertJsonPath('listing.acceptsPayments', true);
        $order($pizza->id)->assertCreated()
            ->assertJsonPath('order.status', OrderStatus::AWAITING_PAYMENT)
            ->assertJsonPath('order.payable', true);

        // Payouts off does not stop sales.
        $this->stripe->setAccount($account->stripe_account_id, ['payouts_enabled' => false]);
        app(\App\Services\Payments\PaymentAccountService::class)->sync($account->fresh());
        $order($pizza->id)->assertCreated();

        // Stripe stops the account: `account.updated` arrives and sales stop.
        $this->stripe->setAccount($account->stripe_account_id, ['charges_enabled' => false]);
        $this->connectEvent('account.updated', $account->stripe_account_id, $account->stripe_account_id)->assertOk();
        $order($pizza->id)->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');

        // A paid reservation is gated the same way.
        config(['orders.reservations.payment' => 'full']);
        $haircut = $this->service($this->shop);
        $book = fn () => $this->actingAs($this->customer)->postJson("/api/businesses/{$this->shop->id}/reservations", [
            'idempotencyKey' => 'key-'.bin2hex(random_bytes(6)),
            'itemId' => $haircut->id,
            'startsAt' => now()->addDays(2)->setTime(10, 0)->toIso8601String(),
        ]);
        $book()->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
        $this->stripe->activate($account->stripe_account_id);
        $this->connectEvent('account.updated', $account->stripe_account_id, $account->stripe_account_id)->assertOk();
        $paymentOrderId = $book()->assertCreated()->json('reservation.payment.orderId');
        $this->assertSame([100, 30, true], [
            Order::query()->findOrFail($paymentOrderId)->fee_bps,
            Order::query()->findOrFail($paymentOrderId)->fee_minor,
            Order::query()->findOrFail($paymentOrderId)->fee_refundable,
        ]);

        // A catalog in a currency the account does not settle in.
        $euro = $this->listing(User::factory()->create());
        $this->connect($euro);
        $croissant = $this->product($euro, ['currency' => 'EUR']);
        $this->placeOrder($this->customer, $euro, [['itemId' => $croissant->id, 'quantity' => 1]])
            ->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
    }

    public function test_an_order_below_the_card_minimum_is_refused(): void
    {
        $this->enablePayments();
        $this->connect($this->shop);
        $gum = $this->product($this->shop, ['name' => 'Gum', 'price_minor' => 49, 'stock' => 3]);
        $mint = $this->product($this->shop, ['name' => 'Mint', 'price_minor' => 50]);

        $this->placeOrder($this->customer, $this->shop, [['itemId' => $gum->id, 'quantity' => 1]])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BELOW_MINIMUM')
            ->assertJsonPath('minimumMinor', 50);
        $this->assertSame(3, $this->stock($gum));

        // Exactly the minimum: allowed, and the 1% fee rounds to one cent.
        $id = $this->placeOrder($this->customer, $this->shop, [['itemId' => $mint->id, 'quantity' => 1]])
            ->assertCreated()->json('order.id');
        $this->assertSame(1, Order::query()->findOrFail($id)->fee_minor);

        // Two below the minimum make an order above it.
        $this->placeOrder($this->customer, $this->shop, [['itemId' => $gum->id, 'quantity' => 2]])->assertCreated();
    }

    public function test_the_fee_and_the_refund_rule_are_copied_onto_the_order_and_a_change_applies_to_new_orders_only(): void
    {
        $this->enablePayments();
        $account = $this->connect($this->shop);
        $pizza = $this->product($this->shop);   // 12.50
        $place = fn (int $quantity = 1) => Order::query()->findOrFail(
            $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => $quantity]])->assertCreated()->json('order.id'),
        );

        // Defaults before any setting exists: 1%, fee returned on refunds.
        $first = $place();
        $this->assertSame([100, 13, true, $account->stripe_account_id], [$first->fee_bps, $first->fee_minor, $first->fee_refundable, $first->stripe_account_id]);

        // The app has no fee route (3-17 review): not for an API admin, not for anyone.
        $apiAdmin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($apiAdmin)->putJson('/api/admin/payments/fee', ['feeBps' => 250])->assertNotFound();
        $this->actingAs($apiAdmin)->getJson('/api/admin/payments/fee')->assertNotFound();
        $this->assertSame(0, PlatformFeeSetting::query()->count());

        // Only the web admin changes it (2FA, audited), within 0 to 10%.
        $webAdmin = $this->makeAdmin();
        $admin = $webAdmin->user;
        $this->signInAdmin($webAdmin);
        $this->adminPost('/admin/fees', ['fee_percent' => '10.01', 'refund_returns_fee' => '1'])->assertRedirect();
        $this->assertAdminErrors('fee_percent');
        $this->adminPost('/admin/fees', ['fee_percent' => '-1', 'refund_returns_fee' => '1'])->assertRedirect();
        $this->assertAdminErrors('fee_percent');
        $this->adminPost('/admin/fees', [])->assertRedirect();
        $this->assertAdminErrors(['fee_percent', 'refund_returns_fee']);
        $this->assertSame(0, PlatformFeeSetting::query()->count());

        $this->adminPost('/admin/fees', ['fee_percent' => '2.5', 'refund_returns_fee' => '1'])->assertRedirect('/admin/fees');
        $this->assertSame(['feeBps' => 250, 'refundReturnsFee' => true], app(PlatformFeeSettings::class)->current());
        $second = $place(2);    // 25.00 at 2.5% = 0.625 -> 0.63
        $this->assertSame([250, 63, true], [$second->fee_bps, $second->fee_minor, $second->fee_refundable]);

        // Q9 switched off, the fee unchanged.
        $this->adminPost('/admin/fees', ['fee_percent' => '2.50', 'refund_returns_fee' => '0'])->assertRedirect('/admin/fees');
        $this->assertSame(['feeBps' => 250, 'refundReturnsFee' => false], app(PlatformFeeSettings::class)->current());
        $this->assertSame(2, PlatformFeeSetting::query()->count());
        $this->assertSame(2, \App\Models\AdminAuditLog::query()->where('action', 'fees.changed')->count());
        $third = $place();
        $this->assertSame([250, 31, false], [$third->fee_bps, $third->fee_minor, $third->fee_refundable]);

        // A fee of zero is stored as zero.
        app(PlatformFeeSettings::class)->change(0, null, $admin);
        $this->assertSame([0, 0], [$place()->fee_bps, $place()->fee_minor]);

        // Earlier orders keep what they were created with; every change is a row.
        $this->assertSame([100, 13, true], [$first->fresh()->fee_bps, $first->fresh()->fee_minor, $first->fresh()->fee_refundable]);
        $this->assertSame([250, 63], [$second->fresh()->fee_bps, $second->fresh()->fee_minor]);
        $this->assertSame([250, 250, 0], PlatformFeeSetting::query()->orderBy('id')->pluck('fee_bps')->all());
        $this->assertSame($admin->id, PlatformFeeSetting::query()->latest('id')->first()->changed_by_user_id);

        // The business sees its fee; the customer does not.
        $this->actingAs($this->owner)->getJson("/api/businesses/mine/{$this->shop->id}/orders/{$second->id}")
            ->assertOk()->assertJsonPath('order.feeMinor', 63)->assertJsonPath('order.feeBps', 250);
        $this->actingAs($this->customer)->getJson("/api/orders/{$second->id}")
            ->assertOk()->assertJsonMissingPath('order.feeMinor');
    }

    public function test_a_draft_gets_its_terms_checked_again_when_it_is_submitted(): void
    {
        $pizza = $this->product($this->shop);
        // Drafted while payments were off: no terms yet.
        $early = $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]], ['draft' => true])
            ->assertCreated()->json('order.id');

        $this->enablePayments();
        // Submitting is placing the order: the business cannot charge yet.
        $this->actingAs($this->customer)->postJson("/api/orders/{$early}/submit")
            ->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
        $this->assertSame(OrderStatus::DRAFT, Order::query()->findOrFail($early)->status);

        $account = $this->connect($this->shop);
        $this->actingAs($this->customer)->postJson("/api/orders/{$early}/submit")->assertOk();
        $this->assertSame([100, 13, $account->stripe_account_id], [
            Order::query()->findOrFail($early)->fee_bps,
            Order::query()->findOrFail($early)->fee_minor,
            Order::query()->findOrFail($early)->stripe_account_id,
        ]);

        // Drafted with terms, then Stripe stops the account before the submit.
        $late = $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]], ['draft' => true])
            ->assertCreated()->json('order.id');
        $this->stripe->setAccount($account->stripe_account_id, ['charges_enabled' => false]);
        app(\App\Services\Payments\PaymentAccountService::class)->sync($account);
        $this->actingAs($this->customer)->postJson("/api/orders/{$late}/submit")
            ->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
    }
}
