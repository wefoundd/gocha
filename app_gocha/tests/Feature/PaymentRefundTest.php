<?php

namespace Tests\Feature;

use App\Jobs\Payments\RefundOrder;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\PaymentReconciliationIssue;
use App\Models\User;
use App\Services\Payments\PlatformFeeSettings;
use App\Services\Payments\RefundService;
use App\Services\Payments\StripeGatewayException;
use App\Support\OrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommerceFixtures;
use Tests\Support\PaymentFixtures;
use Tests\TestCase;

/**
 * Refunds (3-14, docs/design/payments-stripe.md section 4): the queued refund
 * of anything 3-10 flagged, once per order; the Q9 fee rule from the order's
 * own copy; the fee top-up after a dashboard refund; the owner's refund.
 */
class PaymentRefundTest extends TestCase
{
    use CommerceFixtures;
    use PaymentFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $customer;

    private BusinessListing $shop;

    private CatalogItem $pizza;

    private string $acct;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enablePayments();
        $this->owner = User::factory()->create();
        $this->customer = User::factory()->create();
        $this->shop = $this->listing($this->owner);
        $this->acct = $this->connect($this->shop)->stripe_account_id;
        $this->pizza = $this->product($this->shop);   // 12.50, fee 0.13
    }

    private function paid(int $quantity = 1): Order
    {
        return $this->payAtStripe($this->orderWithIntent($this->customer, $this->shop, $this->pizza, $quantity));
    }

    private function businessCancel(Order $order, array $extra = [])
    {
        return $this->actingAs($this->owner)->postJson(
            "/api/businesses/mine/{$this->shop->id}/orders/{$order->id}/transition",
            ['to' => OrderStatus::CANCELLED] + $extra,
        );
    }

    private function ownerRefund(Order $order, array $body = [])
    {
        return $this->actingAs($this->owner)->postJson("/api/businesses/mine/{$this->shop->id}/orders/{$order->id}/refunds", $body);
    }

    /** The refund webhook Stripe sends for a refund we created. */
    private function confirm(OrderRefund $refund): void
    {
        $this->connectEvent('refund.updated', $refund->stripe_refund_id, $this->acct)->assertOk();
    }

    public function test_a_business_cancel_queues_one_refund_and_the_order_is_refunded_when_stripe_confirms(): void
    {
        Queue::fake();
        $order = $this->paid();

        $this->businessCancel($order)->assertOk()->assertJsonPath('order.refundRequested', true);

        // The cancel only asks. The refund is a queued job carrying the order id.
        Queue::assertPushed(RefundOrder::class, fn (RefundOrder $job) => $job->orderId === $order->id);
        Queue::assertPushed(RefundOrder::class, 1);
        $this->assertSame([], $this->stripe->callsTo('createRefund'));
        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);

        $this->stripe->refundStatus = 'pending';
        (new RefundOrder($order->id))->handle(app(RefundService::class));

        $call = $this->stripe->callsTo('createRefund')[0];
        $this->assertSame($this->acct, $call['account']);
        $this->assertSame("gocha:order:{$order->id}:refund:1", $call['key']);
        $this->assertSame(
            ['payment_intent' => $order->payment_intent_id, 'amount' => 1250, 'refund_application_fee' => true],
            array_diff_key($call['params'], ['metadata' => 1]),
        );
        // Asked for is not refunded.
        $this->assertSame([OrderStatus::CANCELLED, true], [$order->fresh()->status, $order->fresh()->needsRefund()]);

        $refund = OrderRefund::query()->sole();
        $this->stripe->setRefundStatus($refund->stripe_refund_id, 'succeeded');
        $this->confirm($refund);
        $this->assertSame([OrderStatus::REFUNDED, false], [$order->fresh()->status, $order->fresh()->needsRefund()]);
    }

    public function test_the_refund_job_is_idempotent_per_order(): void
    {
        $this->stripe->refundStatus = 'pending';
        $order = $this->paid();
        $this->businessCancel($order)->assertOk();   // sync queue: the job ran once here

        $job = fn () => (new RefundOrder($order->id))->handle(app(RefundService::class));
        $job();
        $job();
        $this->artisan('gocha:orders-expire')->assertSuccessful();   // the every-minute sweep

        $this->assertCount(1, $this->stripe->callsTo('createRefund'));
        $this->assertSame(1, OrderRefund::query()->count());
        $this->assertCount(1, $this->stripe->refunds);

        // Stripe did not answer the first time (the row exists, nothing came
        // back): the retry sends the SAME key, so Stripe cannot refund twice.
        $lost = $this->paid();
        $this->stripe->failNext('createRefund', new StripeGatewayException('api_connection_error', null, true));
        $this->businessCancel($lost)->assertOk();    // never fails the owner's request
        $row = OrderRefund::query()->where('order_id', $lost->id)->sole();
        $this->assertSame(['created', null], [$row->status, $row->stripe_refund_id]);

        (new RefundOrder($lost->id))->handle(app(RefundService::class));
        (new RefundOrder($lost->id))->handle(app(RefundService::class));

        $keys = array_column(array_filter($this->stripe->callsTo('createRefund'), fn ($call) => $call['params']['payment_intent'] === $lost->payment_intent_id), 'key');
        $this->assertSame(["gocha:order:{$lost->id}:refund:1", "gocha:order:{$lost->id}:refund:1"], array_values($keys));
        $this->assertSame(1, OrderRefund::query()->where('order_id', $lost->id)->count());
        $this->assertSame(1250, $this->stripe->charges[$lost->fresh()->charge_id]['amount_refunded']);

        // An order nobody flagged, an unpaid order, and one paid without Stripe are left alone.
        $kept = $this->paid();
        (new RefundOrder($kept->id))->handle(app(RefundService::class));
        $unpaid = $this->orderWithIntent($this->customer, $this->shop, $this->pizza);
        (new RefundOrder($unpaid->id))->handle(app(RefundService::class));
        (new RefundOrder(999_999))->handle(app(RefundService::class));
        $this->assertSame(2, OrderRefund::query()->count());
    }

    public function test_a_refund_stripe_refuses_is_recorded_and_tried_again_a_limited_number_of_times(): void
    {
        config(['payments.refunds.max_failed_attempts' => 2]);
        $order = $this->paid();
        $refuse = fn () => $this->stripe->failNext('createRefund', new StripeGatewayException('insufficient_funds', 400));

        $refuse();
        $this->businessCancel($order)->assertOk();
        $this->assertSame(['failed', 'insufficient_funds'], [OrderRefund::query()->sole()->status, OrderRefund::query()->sole()->failure_reason]);
        $this->assertTrue($order->fresh()->needsRefund());

        // The sweep tries again under a new key (a new refund), and stops at the limit.
        $refuse();
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertSame(
            ["gocha:order:{$order->id}:refund:1", "gocha:order:{$order->id}:refund:2"],
            array_column($this->stripe->callsTo('createRefund'), 'key'),
        );
        $this->assertSame(2, PaymentReconciliationIssue::query()->where('type', 'refund_refused')->count());
        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
    }

    public function test_the_fee_goes_back_or_stays_by_the_orders_own_copy_of_the_q9_setting(): void
    {
        $returns = $this->paid();                               // created while Q9 is on
        app(PlatformFeeSettings::class)->change(null, false, null);
        $keeps = $this->paid();                                 // created while Q9 is off
        app(PlatformFeeSettings::class)->change(null, true, null);

        $this->businessCancel($returns)->assertOk();
        $this->businessCancel($keeps)->assertOk();

        $flags = array_column(array_column($this->stripe->callsTo('createRefund'), 'params'), 'refund_application_fee');
        $this->assertSame([true, false], $flags, 'The setting at creation decides, not the setting at refund time');
        $this->assertSame(13, $this->stripe->fees[$returns->fresh()->application_fee_id]['amount_refunded']);
        $this->assertSame(0, $this->stripe->fees[$keeps->fresh()->application_fee_id]['amount_refunded']);
        $this->assertSame([], $this->stripe->feeRefunds);

        // An order with no fee sends no flag at all.
        app(PlatformFeeSettings::class)->change(0, null, null);
        $free = $this->paid();
        $this->businessCancel($free)->assertOk();
        $calls = $this->stripe->callsTo('createRefund');
        $this->assertArrayNotHasKey('refund_application_fee', end($calls)['params']);
    }

    public function test_a_dashboard_refund_cannot_return_the_fee_so_it_is_topped_up(): void
    {
        // Full refund in the Stripe Dashboard: the whole fee goes back.
        $full = $this->paid();
        $feeId = $full->fresh()->application_fee_id;
        $this->stripe->dashboardRefund($full->payment_intent_id, 1250);
        $this->connectEvent('charge.refunded', $full->charge_id, $this->acct)->assertOk();

        $this->assertSame(OrderStatus::REFUNDED, $full->fresh()->status);
        $this->assertSame([['fee' => $feeId, 'amount' => 13, 'key' => "gocha:order:{$full->id}:feerefund:13"]], $this->stripe->feeRefunds);

        // The other event for the same refund: nothing more to return.
        $this->connectEvent('refund.updated', OrderRefund::query()->where('order_id', $full->id)->value('stripe_refund_id'), $this->acct)->assertOk();
        $this->assertCount(1, $this->stripe->feeRefunds);

        // Partial refunds return the fee in proportion, rounded down, and never more than the fee.
        $partial = $this->paid(8);                               // 100.00, fee 1.00
        $partialFee = $partial->fresh()->application_fee_id;
        $this->stripe->dashboardRefund($partial->payment_intent_id, 2550);
        $this->connectEvent('charge.refunded', $partial->charge_id, $this->acct)->assertOk();
        $this->assertSame(25, $this->stripe->fees[$partialFee]['amount_refunded']);   // 25.5 -> 25
        $this->assertSame(OrderStatus::PAID, $partial->fresh()->status);

        $this->stripe->dashboardRefund($partial->payment_intent_id, 7450);
        $this->connectEvent('charge.refunded', $partial->charge_id, $this->acct)->assertOk();
        $this->assertSame(100, $this->stripe->fees[$partialFee]['amount_refunded']);
        $this->assertSame(OrderStatus::REFUNDED, $partial->fresh()->status);

        // A pending dashboard refund returns nothing yet.
        $pending = $this->paid();
        $this->stripe->dashboardRefund($pending->payment_intent_id, 1250, 'pending');
        $this->connectEvent('charge.refunded', $pending->charge_id, $this->acct)->assertOk();
        $this->assertSame(0, $this->stripe->fees[$pending->fresh()->application_fee_id]['amount_refunded']);

        // An order whose Q9 copy says Gocha keeps its fee is not topped up.
        app(PlatformFeeSettings::class)->change(null, false, null);
        $keeps = $this->paid();
        $this->stripe->dashboardRefund($keeps->payment_intent_id, 1250);
        $before = count($this->stripe->feeRefunds);
        $this->connectEvent('charge.refunded', $keeps->charge_id, $this->acct)->assertOk();
        $this->assertSame(OrderStatus::REFUNDED, $keeps->fresh()->status);
        $this->assertCount($before, $this->stripe->feeRefunds);

        // Our own refund already returned the fee through Stripe: no top-up on top.
        app(PlatformFeeSettings::class)->change(null, true, null);
        $own = $this->paid();
        $this->businessCancel($own)->assertOk();
        $this->confirm(OrderRefund::query()->where('order_id', $own->id)->sole());
        $this->assertCount($before, $this->stripe->feeRefunds);
        $this->assertSame(13, $this->stripe->fees[$own->fresh()->application_fee_id]['amount_refunded']);
    }

    public function test_the_owner_refunds_part_or_all_and_never_more_than_was_paid(): void
    {
        $order = $this->paid(2);   // 25.00
        $stranger = User::factory()->create();

        $this->actingAs($this->customer)->postJson("/api/businesses/mine/{$this->shop->id}/orders/{$order->id}/refunds")->assertForbidden();
        $this->actingAs($stranger)->postJson("/api/businesses/mine/{$this->shop->id}/orders/{$order->id}/refunds")->assertForbidden();
        // Another business's order is not there.
        $other = $this->listing($this->owner);
        $this->actingAs($this->owner)->postJson("/api/businesses/mine/{$other->id}/orders/{$order->id}/refunds")->assertNotFound();
        $this->ownerRefund($order, ['amountMinor' => 0])->assertStatus(422);
        $this->ownerRefund($order, ['amountMinor' => 2501])->assertStatus(422)
            ->assertJsonPath('code', 'REFUND_EXCEEDS_PAYMENT')->assertJsonPath('remainingMinor', 2500);
        $this->assertSame([], $this->stripe->callsTo('createRefund'));

        // A partial refund: recorded, the order carries on.
        $this->ownerRefund($order, ['amountMinor' => 1000, 'reason' => 'One was cold'])->assertCreated()
            ->assertJsonPath('refund.amountMinor', 1000)->assertJsonPath('refund.status', 'succeeded')
            ->assertJsonPath('order.status', OrderStatus::PAID);
        $this->ownerRefund($order, ['amountMinor' => 1501])->assertStatus(422)->assertJsonPath('remainingMinor', 1500);

        // No amount: everything that is left. Then nothing is left.
        $this->ownerRefund($order)->assertCreated()->assertJsonPath('refund.amountMinor', 1500)
            ->assertJsonPath('order.status', OrderStatus::REFUNDED);
        $this->ownerRefund($order)->assertStatus(422)->assertJsonPath('remainingMinor', 0);

        $this->assertSame(
            ["gocha:order:{$order->id}:refund:1", "gocha:order:{$order->id}:refund:2"],
            array_column($this->stripe->callsTo('createRefund'), 'key'),
        );
        $this->assertSame([$this->owner->id, 'business'], [OrderRefund::query()->first()->requested_by_user_id, OrderRefund::query()->first()->source]);

        // A refund Stripe refuses frees its amount again.
        $second = $this->paid();
        $this->stripe->failNext('createRefund', new StripeGatewayException('charge_disputed', 400));
        $this->ownerRefund($second, ['amountMinor' => 500])->assertStatus(409)->assertJsonPath('code', 'REFUND_REFUSED')->assertJsonPath('reason', 'charge_disputed');
        $this->ownerRefund($second)->assertCreated()->assertJsonPath('refund.amountMinor', 1250);

        // Unpaid, or paid without a card payment: nothing to refund.
        $unpaid = $this->orderWithIntent($this->customer, $this->shop, $this->pizza);
        $this->ownerRefund($unpaid)->assertStatus(409)->assertJsonPath('code', 'NOT_REFUNDABLE');
    }

    public function test_a_refund_stripe_did_not_answer_keeps_its_amount_and_a_retap_never_refunds_twice(): void
    {
        $order = $this->paid(2);   // 25.00
        $key = "gocha:order:{$order->id}:refund:1";

        // Stripe made the refund but the answer was lost on the way back.
        $this->stripe->failNext('createRefund', new StripeGatewayException('api_connection_error', null, true));
        $this->ownerRefund($order, ['amountMinor' => 500])->assertStatus(202)
            ->assertJsonPath('refund.status', 'created')->assertJsonPath('refund.amountMinor', 500);
        $sent = $this->stripe->callsTo('createRefund')[0];
        $this->stripe->createRefund($this->acct, $sent['params'], $sent['key']);
        $this->assertCount(1, $this->stripe->refunds);

        // The row still holds its 5.00.
        $row = OrderRefund::query()->where('order_id', $order->id)->sole();
        $this->assertSame(['created', null], [$row->status, $row->stripe_refund_id]);
        $this->ownerRefund($order, ['amountMinor' => 2100])->assertStatus(409)->assertJsonPath('code', 'REFUND_PENDING');

        // The owner taps again: the same row, the same key, the refund Stripe already made.
        $this->ownerRefund($order, ['amountMinor' => 500])->assertCreated()
            ->assertJsonPath('refund.id', $row->id)->assertJsonPath('refund.status', 'succeeded');
        // Our first call, Stripe's own record of it (above), the retap: one key.
        $this->assertSame([$key, $key, $key], array_column($this->stripe->callsTo('createRefund'), 'key'));
        $this->assertCount(1, $this->stripe->refunds, 'One refund at Stripe');
        $this->assertSame(1, OrderRefund::query()->where('order_id', $order->id)->count());

        // A tap with no amount while one is unanswered resends that one, not "everything left".
        $this->stripe->failNext('createRefund', new StripeGatewayException('rate_limit', 429, true));
        $this->ownerRefund($order, ['amountMinor' => 700])->assertStatus(202);
        $this->ownerRefund($order)->assertCreated()->assertJsonPath('refund.amountMinor', 700);
        $this->assertCount(2, $this->stripe->refunds);
        $this->assertSame([500, 700], OrderRefund::query()->where('order_id', $order->id)->orderBy('seq')->pluck('amount_minor')->map(fn ($a) => (int) $a)->all());
    }

    public function test_the_sweep_resends_unanswered_refunds_with_the_same_key(): void
    {
        // An owner's refund Stripe did not answer.
        $owners = $this->paid();
        $this->stripe->failNext('createRefund', new StripeGatewayException('api_connection_error', null, true));
        $this->ownerRefund($owners, ['amountMinor' => 400])->assertStatus(202);

        // An owner's row orphaned between the insert and the call (the process died).
        $orphan = $this->paid();
        OrderRefund::query()->create([
            'order_id' => $orphan->id, 'seq' => 1, 'amount_minor' => 1250, 'currency' => 'USD',
            'status' => 'created', 'source' => 'business', 'refund_application_fee' => true,
            'requested_by_user_id' => $this->owner->id,
        ]);

        // Too fresh: the request that made the row may still be sending it.
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertCount(1, $this->stripe->callsTo('createRefund'));

        $this->travel(2)->minutes();
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $keys = array_column($this->stripe->callsTo('createRefund'), 'key');
        $this->assertSame(["gocha:order:{$owners->id}:refund:1", "gocha:order:{$owners->id}:refund:1", "gocha:order:{$orphan->id}:refund:1"], $keys);
        $this->assertSame(['succeeded', 400], [OrderRefund::query()->where('order_id', $owners->id)->sole()->status, (int) OrderRefund::query()->where('order_id', $owners->id)->sole()->amount_minor]);
        $this->assertSame('succeeded', OrderRefund::query()->where('order_id', $orphan->id)->sole()->status);
        $this->assertSame(OrderStatus::REFUNDED, $orphan->fresh()->status);

        // Older than Stripe keeps a key for: looked up at Stripe first, never made twice.
        $late = $this->paid();
        $this->stripe->failNext('createRefund', new StripeGatewayException('api_connection_error', null, true));
        $this->ownerRefund($late, ['amountMinor' => 300])->assertStatus(202);
        $sent = collect($this->stripe->callsTo('createRefund'))->last();
        $made = $this->stripe->createRefund($this->acct, $sent['params'], $sent['key']);   // Stripe did make it
        $this->travel(30)->hours();
        $before = count($this->stripe->callsTo('createRefund'));
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertCount($before, $this->stripe->callsTo('createRefund'));
        $this->assertSame([$made['id'], 'succeeded'], [
            OrderRefund::query()->where('order_id', $late->id)->sole()->stripe_refund_id,
            OrderRefund::query()->where('order_id', $late->id)->sole()->status,
        ]);
    }

    public function test_a_paid_reservation_is_refunded_through_the_same_path(): void
    {
        config(['orders.reservations.payment' => 'full']);
        $haircut = $this->service($this->shop);   // 30.00, fee 0.30
        $book = function (string $time) use ($haircut): array {
            $reservation = $this->actingAs($this->customer)->postJson("/api/businesses/{$this->shop->id}/reservations", [
                'idempotencyKey' => 'key-'.bin2hex(random_bytes(6)),
                'itemId' => $haircut->id,
                'startsAt' => now()->addDays(2)->setTimeFromTimeString($time)->toIso8601String(),
            ])->assertCreated()->json('reservation');
            $this->actingAs($this->customer)->postJson("/api/orders/{$reservation['payment']['orderId']}/payment")->assertOk();

            return [$reservation['id'], $this->payAtStripe(Order::query()->findOrFail($reservation['payment']['orderId']))];
        };
        $move = fn (int $id, string $to, array $extra = []) => $this->actingAs($this->owner)
            ->postJson("/api/businesses/mine/{$this->shop->id}/reservations/{$id}/transition", ['to' => $to] + $extra);

        // The business cancels a confirmed, paid booking: it cannot keep the money.
        [$id, $payment] = $book('10:00');
        $move($id, 'confirmed')->assertOk();
        $move($id, 'cancelled', ['refund' => false])->assertStatus(422)->assertJsonPath('code', 'REFUND_REQUIRED');
        $this->assertSame([], $this->stripe->callsTo('createRefund'));
        $move($id, 'cancelled')->assertOk();
        $this->assertSame(3000, $this->stripe->callsTo('createRefund')[0]['params']['amount']);
        $this->confirm(OrderRefund::query()->where('order_id', $payment->id)->sole());
        $this->assertSame(OrderStatus::REFUNDED, $payment->fresh()->status);

        // The customer cancels after confirmation: no automatic refund; the owner decides, and can refund.
        [$id, $payment] = $book('12:00');
        $move($id, 'confirmed')->assertOk();
        $this->actingAs($this->customer)->postJson("/api/reservations/{$id}/cancel")->assertOk();
        $this->assertCount(1, $this->stripe->callsTo('createRefund'));
        $this->ownerRefund($payment, ['amountMinor' => 1500])->assertCreated()->assertJsonPath('order.status', OrderStatus::CANCELLED);
        $this->assertCount(2, $this->stripe->callsTo('createRefund'));
    }

    public function test_refunds_can_be_paused_and_resume_and_still_run_with_payments_switched_off(): void
    {
        $order = $this->paid();

        config(['payments.refunds_paused' => true]);
        $this->businessCancel($order)->assertOk();
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertSame([], $this->stripe->callsTo('createRefund'));
        $this->assertTrue($order->fresh()->needsRefund());

        // The kill switch stops new payments; money already taken still goes back.
        config(['payments.refunds_paused' => false, 'orders.payments_enabled' => false]);
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertCount(1, $this->stripe->callsTo('createRefund'));
        $this->confirm(OrderRefund::query()->sole());
        $this->assertSame(OrderStatus::REFUNDED, $order->fresh()->status);
    }
}
