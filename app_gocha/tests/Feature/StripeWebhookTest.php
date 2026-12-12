<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\BusinessStripeAccount;
use App\Models\CatalogItem;
use App\Models\CommerceTransition;
use App\Models\Order;
use App\Models\OrderDispute;
use App\Models\OrderRefund;
use App\Models\PaymentLedgerEntry;
use App\Models\PaymentReconciliationIssue;
use App\Models\StripeEvent;
use App\Models\User;
use App\Services\Payments\StripeGatewayException;
use App\Services\Payments\StripeWebhookService;
use App\Support\OrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Stripe\WebhookSignature;
use Tests\Support\CommerceFixtures;
use Tests\Support\PaymentFixtures;
use Tests\TestCase;

/**
 * The Stripe webhooks (3-14, docs/design/payments-stripe.md section 3): the
 * only thing that marks an order paid or refunded. Signature first, each
 * event once, and state read from Stripe so events may arrive in any order.
 */
class StripeWebhookTest extends TestCase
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
        $this->pizza = $this->product($this->shop, ['stock' => 10]);   // 12.50, fee 0.13
    }

    private function order(int $quantity = 1): Order
    {
        return $this->orderWithIntent($this->customer, $this->shop, $this->pizza, $quantity);
    }

    private function paidEvent(Order $order, array $overrides = [])
    {
        return $this->connectEvent('payment_intent.succeeded', $order->payment_intent_id, $this->acct, $overrides);
    }

    // ---- Signature --------------------------------------------------------

    public function test_a_bad_signature_is_refused_and_nothing_is_stored_or_changed(): void
    {
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);
        $event = [
            'id' => 'evt_forged', 'object' => 'event', 'type' => 'payment_intent.succeeded', 'livemode' => false,
            'created' => time(), 'account' => $this->acct, 'data' => ['object' => ['id' => $order->payment_intent_id]],
        ];
        $payload = json_encode($event);
        $calls = count($this->stripe->calls);

        $attempts = [
            'no signature' => '',
            'not a signature' => 'hello',
            'wrong secret' => WebhookSignature::generateSignatureHeader($payload, 'whsec_wrong', time()),
            // The platform endpoint's secret does not open the connect endpoint.
            'other endpoint secret' => WebhookSignature::generateSignatureHeader($payload, 'whsec_platform_fake', time()),
            // A real signature, replayed after the tolerance.
            'too old' => WebhookSignature::generateSignatureHeader($payload, 'whsec_connect_fake', time() - 301),
            // A real signature for another body.
            'other body' => WebhookSignature::generateSignatureHeader($payload.' ', 'whsec_connect_fake', time()),
        ];
        foreach ($attempts as $what => $signature) {
            $this->deliver('connect', 'whsec_connect_fake', $event, $signature)
                ->assertStatus(400)->assertJsonPath('code', 'WEBHOOK_SIGNATURE_INVALID');
            $this->assertSame(0, StripeEvent::query()->count(), $what);
        }
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $order->fresh()->status);
        $this->assertCount($calls, $this->stripe->calls, 'An unverified event never makes us call Stripe');

        // No secret configured: nothing can be verified, so nothing is accepted.
        config(['payments.stripe.webhook_secret_connect' => '']);
        $this->deliver('connect', '', $event)->assertStatus(400);
        $this->assertSame(0, StripeEvent::query()->count());

        // The same event, properly signed, is handled.
        config(['payments.stripe.webhook_secret_connect' => 'whsec_connect_fake']);
        $this->deliver('connect', 'whsec_connect_fake', $event)->assertOk();
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
    }

    // ---- Paid -------------------------------------------------------------

    public function test_a_succeeded_payment_marks_the_order_paid_and_writes_the_ledger(): void
    {
        $order = $this->order();
        $chargeId = $this->stripe->succeed($order->payment_intent_id);

        $this->paidEvent($order)->assertOk();

        $order = $order->fresh();
        $this->assertSame([OrderStatus::PAID, $chargeId, null], [$order->status, $order->charge_id, $order->last_payment_error]);
        $this->assertNotNull($order->application_fee_id);
        $this->assertSame(['processed', 'paid'], [$this->lastEvent()->status, $this->lastEvent()->outcome]);

        // One ledger row for the sale: gross, Gocha's fee and Stripe's fee as Stripe reports them.
        $row = PaymentLedgerEntry::query()->sole();
        $this->assertSame(
            ['charge', 1250, 13, 66, 1171, $order->id, $this->acct, $chargeId],
            [$row->entry_type, $row->gross_minor, $row->gocha_fee_minor, $row->stripe_fee_minor, $row->net_minor, $row->order_id, $row->stripe_account_id, $row->stripe_object_id],
        );
        $this->assertSame($row->net_minor, $row->gross_minor - $row->gocha_fee_minor - $row->stripe_fee_minor);
    }

    public function test_the_same_event_twice_has_one_effect(): void
    {
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);

        $this->paidEvent($order, ['id' => 'evt_once'])->assertOk()->assertJsonMissingPath('duplicate');
        $calls = count($this->stripe->calls);
        $this->paidEvent($order, ['id' => 'evt_once'])->assertOk()->assertJsonPath('duplicate', true);
        $this->paidEvent($order, ['id' => 'evt_once'])->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(1, StripeEvent::query()->where('event_id', 'evt_once')->count());
        $this->assertSame(1, StripeEvent::query()->sole()->attempts);
        $this->assertCount($calls, $this->stripe->calls, 'A repeated event is answered without doing the work again');
        $this->assertSame(1, PaymentLedgerEntry::query()->count());
        $this->assertSame(1, CommerceTransition::query()->where('subject_id', $order->id)->where('to_status', OrderStatus::PAID)->count());

        // Stripe also sends one fact under two event ids (a retry on its side): still one effect.
        $this->paidEvent($order, ['id' => 'evt_twin'])->assertOk();
        $this->assertSame(1, PaymentLedgerEntry::query()->count());
        $this->assertSame(1, CommerceTransition::query()->where('subject_id', $order->id)->where('to_status', OrderStatus::PAID)->count());

        // An event being handled by another request right now is not handled
        // twice, and is not acknowledged either: 409, so Stripe asks again
        // (if that handler dies, the event is not lost).
        StripeEvent::query()->where('event_id', 'evt_twin')->update(['status' => 'processing', 'claimed_at' => now()]);
        $calls = count($this->stripe->calls);
        $this->paidEvent($order, ['id' => 'evt_twin'])->assertStatus(409)->assertJsonPath('code', 'WEBHOOK_IN_PROGRESS');
        $this->assertCount($calls, $this->stripe->calls);
        $this->assertSame('processing', StripeEvent::query()->where('event_id', 'evt_twin')->value('status'));
    }

    public function test_a_handler_that_fails_answers_500_and_the_redelivery_finishes_the_job(): void
    {
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);
        $this->stripe->failNext('retrievePaymentIntent', new StripeGatewayException('api_connection_error', null, true));

        $this->paidEvent($order, ['id' => 'evt_retry'])->assertStatus(500);
        $this->assertSame(['failed', 'stripe_error:api_connection_error:0'], [$this->lastEvent()->status, $this->lastEvent()->last_error]);
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $order->fresh()->status);

        $this->paidEvent($order, ['id' => 'evt_retry'])->assertOk();
        $this->assertSame(['processed', 2, null], [$this->lastEvent()->status, $this->lastEvent()->attempts, $this->lastEvent()->last_error]);
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
    }

    public function test_the_amount_and_currency_come_from_stripe_and_a_mismatch_is_refused(): void
    {
        // Short by one cent.
        $short = $this->order();
        $this->stripe->succeed($short->payment_intent_id, 1249);
        // The event body claims the right amount; it is not what Stripe holds.
        $this->paidEvent($short, ['data' => ['object' => ['id' => $short->payment_intent_id, 'amount_received' => 1250, 'currency' => 'usd']]])->assertOk();
        $this->assertSame([OrderStatus::AWAITING_PAYMENT, null], [$short->fresh()->status, $short->fresh()->paid_at]);
        $this->assertSame('refused_amount_mismatch', $this->lastEvent()->outcome);

        // More than the total is not the order's payment either.
        $over = $this->order();
        $this->stripe->succeed($over->payment_intent_id, 125000);
        $this->paidEvent($over)->assertOk();
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $over->fresh()->status);

        // The right number in another currency.
        $euros = $this->order();
        $this->stripe->succeed($euros->payment_intent_id);
        $this->stripe->intents[$euros->payment_intent_id]['currency'] = 'EUR';
        $this->paidEvent($euros)->assertOk();
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $euros->fresh()->status);

        // Each is kept for a person, with ids and amounts only; none wrote a ledger row.
        $this->assertSame(3, PaymentReconciliationIssue::query()->where('type', 'payment_refused')->count());
        // MySQL's JSON type returns object keys in its own order: compare by key.
        $this->assertSame(Arr::sortRecursive(['code' => 'AMOUNT_MISMATCH', 'amountReceived' => 1249, 'currency' => 'USD']), Arr::sortRecursive(PaymentReconciliationIssue::query()->where('order_id', $short->id)->sole()->details));
        $this->assertSame(0, PaymentLedgerEntry::query()->count());

        // Not actually succeeded at Stripe, whatever the event type says.
        $pending = $this->order();
        $this->paidEvent($pending)->assertOk();
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $pending->fresh()->status);
        $this->assertSame(['ignored', 'not_succeeded'], [$this->lastEvent()->status, $this->lastEvent()->outcome]);
    }

    public function test_events_that_are_not_ours_are_ignored(): void
    {
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);

        // Test-mode events reach a live endpoint and the other way round.
        $this->paidEvent($order, ['livemode' => true])->assertOk();
        $this->assertSame(['ignored', 'wrong_mode'], [$this->lastEvent()->status, $this->lastEvent()->outcome]);

        // An intent we never made.
        $this->connectEvent('payment_intent.succeeded', 'pi_unknown', $this->acct)->assertOk();
        $this->assertSame(['ignored', 'unknown_order'], [$this->lastEvent()->status, $this->lastEvent()->outcome]);

        // Our intent id, announced from another business's Stripe account.
        $other = $this->connect($this->listing(User::factory()->create()))->stripe_account_id;
        $this->connectEvent('payment_intent.succeeded', $order->payment_intent_id, $other)->assertOk();
        $this->assertSame(['ignored', 'unknown_order'], [$this->lastEvent()->status, $this->lastEvent()->outcome]);

        // A connect event with no account, a type we do not handle, a connect type on the platform endpoint.
        $this->connectEvent('payment_intent.succeeded', $order->payment_intent_id, null)->assertOk();
        $this->assertSame('no_account', $this->lastEvent()->outcome);
        $this->connectEvent('customer.created', 'cus_1', $this->acct)->assertOk();
        $this->assertSame('unhandled_type', $this->lastEvent()->outcome);
        $this->platformEvent('payment_intent.succeeded', $order->payment_intent_id)->assertOk();
        $this->assertSame('unhandled_type', $this->lastEvent()->outcome);

        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $order->fresh()->status);
        $this->assertSame(0, PaymentLedgerEntry::query()->count());
    }

    public function test_a_declined_card_is_noted_and_the_customer_can_pay_on_the_same_intent(): void
    {
        $order = $this->order();
        $this->stripe->intents[$order->payment_intent_id]['last_payment_error_code'] = 'insufficient_funds';

        $this->connectEvent('payment_intent.payment_failed', $order->payment_intent_id, $this->acct)->assertOk();

        $this->assertSame([OrderStatus::AWAITING_PAYMENT, 'insufficient_funds'], [$order->fresh()->status, $order->fresh()->last_payment_error]);
        $this->actingAs($this->customer)->getJson("/api/orders/{$order->id}")->assertJsonPath('order.lastPaymentError', 'insufficient_funds');
        $this->actingAs($this->customer)->postJson("/api/orders/{$order->id}/payment")->assertOk();
        $this->assertCount(1, $this->stripe->intents);

        $this->payAtStripe($order);
        // A late `payment_failed` (events are not ordered) does not bring the error back.
        $this->connectEvent('payment_intent.payment_failed', $order->payment_intent_id, $this->acct)->assertOk();
        $this->assertSame([OrderStatus::PAID, null], [$order->fresh()->status, $order->fresh()->last_payment_error]);
    }

    // ---- Late payment -----------------------------------------------------

    public function test_a_payment_that_arrives_after_expiry_is_recorded_and_refunded_in_full(): void
    {
        $order = $this->order(2);   // 25.00, holds 2 of 10
        $intentId = $order->payment_intent_id;

        // The window passes while Stripe is unreachable, so the intent could not be cancelled...
        $this->stripe->failNext('retrievePaymentIntent', new StripeGatewayException('resource_missing', 404));
        $this->stripe->failNext('cancelPaymentIntent', new StripeGatewayException('api_connection_error', null, true));
        $this->travel(16)->minutes();
        $this->artisan('gocha:orders-expire')->assertSuccessful();
        $this->assertSame(OrderStatus::EXPIRED, $order->fresh()->status);
        $this->assertSame(10, $this->stock($this->pizza));

        // ...and the customer's payment goes through.
        $this->stripe->succeed($intentId);
        $this->paidEvent($order)->assertOk();

        $order = $order->fresh();
        // Never `paid`: the stock is gone. Recorded as a late payment, and the
        // money sent back at once; Stripe confirmed the refund, so `refunded`.
        $this->assertSame(OrderStatus::REFUNDED, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('late_payment_refund', $this->lastEvent()->outcome);
        $this->assertSame(
            [OrderStatus::AWAITING_PAYMENT, OrderStatus::EXPIRED, OrderStatus::EXPIRED, OrderStatus::REFUNDED],
            CommerceTransition::query()->where('subject_id', $order->id)->orderBy('id')->pluck('to_status')->all(),
        );
        $this->assertSame(1, CommerceTransition::query()->where('subject_id', $order->id)->where('reason', 'late_payment')->count());
        $this->assertSame(10, $this->stock($this->pizza));

        $refund = $this->stripe->callsTo('createRefund');
        $this->assertCount(1, $refund);
        $this->assertSame(["gocha:order:{$order->id}:refund:1", 2500, true], [$refund[0]['key'], $refund[0]['params']['amount'], $refund[0]['params']['refund_application_fee']]);

        $this->paidEvent($order)->assertOk();
        $this->assertCount(1, $this->stripe->callsTo('createRefund'), 'A repeated late payment event refunds once');
    }

    public function test_a_payment_after_a_cancel_goes_through_the_same_refund_path(): void
    {
        $order = $this->order();
        $this->stripe->failNext('cancelPaymentIntent', new StripeGatewayException('api_connection_error', null, true));
        $this->actingAs($this->customer)->postJson("/api/orders/{$order->id}/cancel")->assertOk();

        $this->stripe->refundStatus = 'pending';   // the business's balance is short
        $this->stripe->succeed($order->payment_intent_id);
        $this->paidEvent($order)->assertOk();

        $order = $order->fresh();
        $this->assertSame([OrderStatus::CANCELLED, true], [$order->status, $order->needsRefund()]);
        $refund = OrderRefund::query()->sole();
        $this->assertSame(['pending', 'system', 1250], [$refund->status, $refund->source, $refund->amount_minor]);

        // The refund completes later.
        $this->stripe->setRefundStatus($refund->stripe_refund_id, 'succeeded');
        $this->connectEvent('refund.updated', $refund->stripe_refund_id, $this->acct)->assertOk();
        $this->assertSame([OrderStatus::REFUNDED, false], [$order->fresh()->status, $order->fresh()->needsRefund()]);
    }

    // ---- Refunds ----------------------------------------------------------

    public function test_a_refund_event_that_arrives_before_the_payment_event_brings_the_order_up_to_date_first(): void
    {
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);
        // The business refunds at once in its dashboard; Stripe delivers the refund first.
        $refundId = $this->stripe->dashboardRefund($order->payment_intent_id, 1250);

        $this->connectEvent('refund.created', $refundId, $this->acct)->assertOk();

        $order = $order->fresh();
        $this->assertSame(OrderStatus::REFUNDED, $order->status);
        $this->assertNotNull($order->paid_at);
        // The audit trail shows both steps, in order.
        $this->assertSame(
            [OrderStatus::AWAITING_PAYMENT, OrderStatus::PAID, OrderStatus::REFUNDED],
            CommerceTransition::query()->where('subject_id', $order->id)->orderBy('id')->pluck('to_status')->all(),
        );
        $this->assertSame(['charge', 'refund'], PaymentLedgerEntry::query()->orderBy('id')->pluck('entry_type')->all());

        // The payment event finally arrives: nothing left to do, and the order stays refunded.
        $this->paidEvent($order)->assertOk();
        $this->assertSame(OrderStatus::REFUNDED, $order->fresh()->status);
        $this->assertSame(2, PaymentLedgerEntry::query()->count());
        $this->assertSame(1, CommerceTransition::query()->where('subject_id', $order->id)->where('to_status', OrderStatus::PAID)->count());
    }

    public function test_only_a_refund_that_succeeded_marks_the_order_refunded(): void
    {
        $order = $this->payAtStripe($this->order());
        $refundId = $this->stripe->dashboardRefund($order->payment_intent_id, 1250, 'pending');

        // Created and pending: the whole amount, but the money has not gone back.
        $this->connectEvent('refund.created', $refundId, $this->acct)->assertOk();
        $this->connectEvent('charge.refunded', $order->charge_id, $this->acct)->assertOk();
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
        $this->assertSame('pending', OrderRefund::query()->sole()->status);

        // An event body claiming success changes nothing: Stripe still says pending.
        $this->connectEvent('refund.updated', $refundId, $this->acct, ['data' => ['object' => ['id' => $refundId, 'status' => 'succeeded']]])->assertOk();
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);

        // It fails (the business's balance never covered it).
        $this->stripe->setRefundStatus($refundId, 'failed', 'insufficient_funds');
        $this->connectEvent('refund.failed', $refundId, $this->acct)->assertOk();
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
        $this->assertSame(['failed', 'insufficient_funds'], [OrderRefund::query()->sole()->status, OrderRefund::query()->sole()->failure_reason]);
        $this->assertSame(1, PaymentReconciliationIssue::query()->where('type', 'refund_failed')->count());

        // A second refund succeeds.
        $second = $this->stripe->dashboardRefund($order->payment_intent_id, 1250);
        // An old `refund.updated` for the failed one arrives late: Stripe's state for it is still failed.
        $this->connectEvent('refund.updated', $refundId, $this->acct)->assertOk();
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
        $this->connectEvent('refund.updated', $second, $this->acct)->assertOk();
        $this->assertSame(OrderStatus::REFUNDED, $order->fresh()->status);
        $this->assertSame('order_refunded', $this->lastEvent()->outcome);
    }

    public function test_a_partial_refund_is_recorded_and_does_not_change_the_status(): void
    {
        $order = $this->payAtStripe($this->order(2));   // 25.00
        $this->actingAs($this->owner)->postJson("/api/businesses/mine/{$this->shop->id}/orders/{$order->id}/transition", ['to' => 'received'])->assertOk();

        $first = $this->stripe->dashboardRefund($order->payment_intent_id, 1000);
        $this->connectEvent('charge.refunded', $order->charge_id, $this->acct)->assertOk();

        $this->assertSame(OrderStatus::RECEIVED, $order->fresh()->status);
        $this->assertSame([[1, 1000, 'succeeded', 'dashboard']], OrderRefund::query()->get()->map(fn ($r) => [$r->seq, $r->amount_minor, $r->status, $r->source])->all());
        $this->assertSame(-1000, PaymentLedgerEntry::query()->where('entry_type', 'refund')->sole()->gross_minor);

        // Both events for the one refund: still one row and one ledger entry.
        $this->connectEvent('refund.created', $first, $this->acct)->assertOk();
        $this->assertSame(1, OrderRefund::query()->count());
        $this->assertSame(2, PaymentLedgerEntry::query()->count());

        // The rest goes back: now the order is refunded.
        $this->stripe->dashboardRefund($order->payment_intent_id, 1500);
        $this->connectEvent('charge.refunded', $order->charge_id, $this->acct)->assertOk();
        $this->assertSame(OrderStatus::REFUNDED, $order->fresh()->status);
        $this->assertSame([1000, 1500], OrderRefund::query()->orderBy('seq')->pluck('amount_minor')->all());
        // gross - fees = net over the whole order.
        $sum = fn (string $column) => (int) PaymentLedgerEntry::query()->where('order_id', $order->id)->sum($column);
        $this->assertSame($sum('net_minor'), $sum('gross_minor') - $sum('gocha_fee_minor') - $sum('stripe_fee_minor'));
        $this->assertSame(0, $sum('gross_minor'));
    }

    // ---- Disputes ---------------------------------------------------------

    public function test_a_dispute_is_recorded_and_only_a_lost_one_closes_the_order(): void
    {
        $order = $this->payAtStripe($this->order());
        $disputeId = $this->stripe->dispute($order->payment_intent_id);

        $this->connectEvent('charge.dispute.created', $disputeId, $this->acct)->assertOk();
        $this->connectEvent('charge.dispute.funds_withdrawn', $disputeId, $this->acct)->assertOk();

        $dispute = OrderDispute::query()->sole();
        $this->assertSame([$order->id, 'needs_response', 1250, 'fraudulent', null], [$dispute->order_id, $dispute->status, $dispute->amount_minor, $dispute->reason, $dispute->closed_at]);
        $this->assertNotNull($dispute->funds_withdrawn_at);
        $this->assertNotNull($dispute->evidence_due_by);
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
        // The withdrawal and Stripe's dispute fee, once.
        $row = PaymentLedgerEntry::query()->where('entry_type', 'dispute')->sole();
        $this->assertSame([-1250, 1500, -2750], [$row->gross_minor, $row->stripe_fee_minor, $row->net_minor]);

        // Lost: the bank took the payment back. Refunded, with its own reason.
        $this->stripe->disputes[$disputeId]['status'] = 'lost';
        $this->connectEvent('charge.dispute.closed', $disputeId, $this->acct)->assertOk();
        $this->assertSame(OrderStatus::REFUNDED, $order->fresh()->status);
        $this->assertSame('dispute_lost', CommerceTransition::query()->where('subject_id', $order->id)->where('to_status', OrderStatus::REFUNDED)->sole()->reason);
        $this->assertNotNull($dispute->fresh()->closed_at);
        $this->assertSame([], $this->stripe->callsTo('createRefund'), 'A lost dispute is not refunded a second time');

        // Won: recorded, the order untouched.
        $kept = $this->payAtStripe($this->order());
        $won = $this->stripe->dispute($kept->payment_intent_id, 'won');
        $this->connectEvent('charge.dispute.closed', $won, $this->acct)->assertOk();
        $this->assertSame(OrderStatus::PAID, $kept->fresh()->status);
        $this->assertSame('won', OrderDispute::query()->where('order_id', $kept->id)->sole()->status);

        // A dispute event that arrives before the payment event still finds a paid order.
        $early = $this->order();
        $this->stripe->succeed($early->payment_intent_id);
        $lost = $this->stripe->dispute($early->payment_intent_id, 'lost');
        $this->connectEvent('charge.dispute.closed', $lost, $this->acct)->assertOk();
        $this->assertSame(OrderStatus::REFUNDED, $early->fresh()->status);
        $this->assertNotNull($early->fresh()->paid_at);
    }

    // ---- Platform endpoint ------------------------------------------------

    public function test_gochas_fee_is_confirmed_from_the_platform_event(): void
    {
        $order = $this->order();
        $chargeId = $this->stripe->succeed($order->payment_intent_id);
        $feeId = $this->stripe->charges[$chargeId]['application_fee'];

        // The fee event can arrive before the payment event: it is recorded, the order is not paid by it.
        $this->platformEvent('application_fee.created', $feeId)->assertOk();
        $this->assertSame([OrderStatus::AWAITING_PAYMENT, $feeId, $chargeId], [$order->fresh()->status, $order->fresh()->application_fee_id, $order->fresh()->charge_id]);
        $this->assertSame(13, PaymentLedgerEntry::query()->sole()->gocha_fee_minor);
        $this->assertSame(0, PaymentReconciliationIssue::query()->count());

        $this->paidEvent($order)->assertOk();
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
        $this->assertSame(1, PaymentLedgerEntry::query()->count());

        // A fee that is not the one the order carries is flagged.
        $this->stripe->fees[$feeId]['amount'] = 99;
        $this->platformEvent('application_fee.refunded', $feeId)->assertOk();
        $issue = PaymentReconciliationIssue::query()->sole();
        // MySQL's JSON type returns object keys in its own order: compare by key.
        $this->assertSame(['application_fee_mismatch', $order->id, Arr::sortRecursive(['expectedMinor' => 13, 'actualMinor' => 99])], [$issue->type, $issue->order_id, Arr::sortRecursive($issue->details)]);

        // The connect secret does not open the platform endpoint.
        $this->deliver('platform', 'whsec_connect_fake', ['id' => 'evt_x', 'type' => 'application_fee.created', 'data' => ['object' => ['id' => $feeId]]])
            ->assertStatus(400);
    }

    public function test_nothing_from_the_event_body_is_stored_or_logged(): void
    {
        $log = $this->captureLogs();
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);

        $this->paidEvent($order, ['data' => ['object' => [
            'id' => $order->payment_intent_id,
            'client_secret' => 'pi_x_secret_LEAK',
            'payment_method_details' => ['card' => ['last4' => '4242', 'fingerprint' => 'FINGERPRINTLEAK']],
            'billing_details' => ['email' => 'leak@example.com'],
        ]]])->assertOk();

        $stored = json_encode(StripeEvent::query()->get()->toArray());
        $logged = implode("\n", $log->getArrayCopy());
        foreach (['LEAK', '4242', 'leak@example.com', 'whsec_', 'sk_test_fake', '_secret_'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
            $this->assertStringNotContainsString($secret, $logged);
        }
        $this->assertStringContainsString('gocha.payments.order_paid', $logged);
    }

    // ---- Review fixes: our key, live claims, replay, claim ownership -------

    public function test_our_own_key_failing_is_retried_and_never_disconnects_the_business(): void
    {
        $log = $this->captureLogs();
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);
        $account = BusinessStripeAccount::query()->where('stripe_account_id', $this->acct)->sole();
        $created = count($this->stripe->callsTo('createAccount'));

        // An expired key, a 401 with no code, a 403 permission error: ours, not the business's.
        foreach ([['platform_api_key_expired', 401], [null, 401], ['secret_key_required', 403], [null, 403]] as $i => [$code, $status]) {
            $this->stripe->failNext('retrievePaymentIntent', new StripeGatewayException($code, $status));
            $this->paidEvent($order, ['id' => 'evt_key_'.$i])->assertStatus(500);

            $this->assertSame('failed', $this->lastEvent()->status);
            $this->assertSame(OrderStatus::AWAITING_PAYMENT, $order->fresh()->status);
            $this->assertNull($account->fresh()->disconnected_at);
            $this->assertTrue($account->fresh()->charges_enabled);
        }

        // The same on an account event: the account is left as it is.
        $this->stripe->failNext('retrieveAccount', new StripeGatewayException('platform_api_key_expired', 401));
        $this->connectEvent('account.updated', $this->acct, $this->acct)->assertStatus(500);
        $this->assertNull($account->fresh()->disconnected_at);

        // Nothing made a new Stripe account, and the owner's next tap does not either.
        $this->actingAs($this->owner)->postJson("/api/businesses/mine/{$this->shop->id}/payments/onboarding-link")->assertOk();
        $this->assertCount($created, $this->stripe->callsTo('createAccount'));
        $this->assertSame($this->acct, $account->fresh()->stripe_account_id);

        // Ops are told, with a code and no secret.
        $logged = implode("\n", $log->getArrayCopy());
        $this->assertStringContainsString(StripeGatewayException::ALERT_PLATFORM_AUTH, $logged);
        $this->assertStringNotContainsString('sk_test_fake', $logged);

        // Fixed key: the redelivery finishes the job.
        $this->paidEvent($order, ['id' => 'evt_key_0'])->assertOk();
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
    }

    public function test_account_invalid_still_means_the_business_disconnected(): void
    {
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);
        $this->stripe->failNext('retrievePaymentIntent', new StripeGatewayException('account_invalid', 403));

        $this->paidEvent($order)->assertOk();
        $this->assertSame(['ignored', 'no_access'], [$this->lastEvent()->status, $this->lastEvent()->outcome]);
        $this->assertNotNull(BusinessStripeAccount::query()->where('stripe_account_id', $this->acct)->value('disconnected_at'));
    }

    public function test_failed_and_stuck_events_are_replayed_with_backoff(): void
    {
        // Failed: Stripe was down when the event came.
        $failed = $this->order();
        $this->stripe->succeed($failed->payment_intent_id);
        $this->stripe->failNext('retrievePaymentIntent', new StripeGatewayException('api_connection_error', null, true));
        $this->paidEvent($failed, ['id' => 'evt_failed'])->assertStatus(500);

        // Stuck: the handler died mid-way and left its claim.
        $stuck = $this->order();
        $this->stripe->succeed($stuck->payment_intent_id);
        $this->stripe->failNext('retrievePaymentIntent', new StripeGatewayException('api_connection_error', null, true));
        $this->paidEvent($stuck, ['id' => 'evt_stuck'])->assertStatus(500);
        StripeEvent::query()->where('event_id', 'evt_stuck')->update(['status' => 'processing', 'claimed_at' => now()]);

        // Stored, never claimed (the process died between the two).
        $lost = $this->order();
        $this->stripe->succeed($lost->payment_intent_id);
        StripeEvent::query()->create([
            'event_id' => 'evt_lost', 'scope' => 'connect', 'type' => 'payment_intent.succeeded',
            'stripe_account_id' => $this->acct, 'object_id' => $lost->payment_intent_id,
            'livemode' => false, 'status' => 'received',
        ]);

        // Too early: the failed one waits its backoff, the claim is still live.
        $this->artisan('gocha:payments-events-replay')->expectsOutput('replayed=0')->assertSuccessful();
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $failed->fresh()->status);

        $this->travel(6)->minutes();
        $this->artisan('gocha:payments-events-replay')->expectsOutput('replayed=3')->expectsOutput('succeeded=3')->assertSuccessful();
        foreach ([$failed, $stuck, $lost] as $order) {
            $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
        }
        $this->assertSame(['processed', 2], [
            StripeEvent::query()->where('event_id', 'evt_failed')->value('status'),
            (int) StripeEvent::query()->where('event_id', 'evt_failed')->value('attempts'),
        ]);

        // Idempotent: nothing left to do.
        $calls = count($this->stripe->calls);
        $this->artisan('gocha:payments-events-replay')->expectsOutput('replayed=0')->assertSuccessful();
        $this->assertCount($calls, $this->stripe->calls);
    }

    public function test_an_event_that_keeps_failing_stops_at_the_cap_and_alerts_once(): void
    {
        config(['payments.webhooks.replay_max_attempts' => 3]);
        $log = $this->captureLogs();
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);
        $down = fn () => $this->stripe->failNext('retrievePaymentIntent', new StripeGatewayException('api_connection_error', null, true));

        $down();
        $this->paidEvent($order, ['id' => 'evt_cap'])->assertStatus(500);       // attempt 1
        $this->travel(6)->minutes();
        $down();
        $this->artisan('gocha:payments-events-replay')->expectsOutput('replayed=1')->expectsOutput('succeeded=0');   // 2
        // The backoff doubles: 5 minutes is not enough now.
        $this->travel(6)->minutes();
        $this->artisan('gocha:payments-events-replay')->expectsOutput('replayed=0');
        $this->travel(5)->minutes();
        $down();
        $this->artisan('gocha:payments-events-replay')->expectsOutput('replayed=1');   // 3
        $this->assertSame(3, (int) $this->lastEvent()->attempts);

        $this->travel(1)->hours();
        $this->artisan('gocha:payments-events-replay')->expectsOutput('replayed=0')->expectsOutput('exhausted=1');
        $this->artisan('gocha:payments-events-replay')->expectsOutput('exhausted=0');
        $this->assertSame(['failed', 'replay_exhausted'], [$this->lastEvent()->status, $this->lastEvent()->outcome]);
        $alerts = array_filter($log->getArrayCopy(), fn ($line) => str_contains($line, StripeWebhookService::ALERT_REPLAY_EXHAUSTED));
        $this->assertCount(1, $alerts, 'Alerted once');
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $order->fresh()->status);

        // Stripe's own redelivery can still finish it.
        $this->paidEvent($order, ['id' => 'evt_cap'])->assertOk();
        $this->assertSame(['processed', 'paid'], [$this->lastEvent()->status, $this->lastEvent()->outcome]);
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
    }

    public function test_only_the_current_claim_holder_writes_the_final_status(): void
    {
        $log = $this->captureLogs();
        $order = $this->order();
        $this->stripe->succeed($order->payment_intent_id);

        // While this handler runs, it passes the stale limit and another
        // delivery takes the event over (a new claim token).
        $this->stripe->beforeNext('retrievePaymentIntent', fn () => StripeEvent::query()
            ->where('event_id', 'evt_slow')
            ->update(['claim_token' => str_repeat('b', 32), 'claimed_at' => now()]));
        $this->paidEvent($order, ['id' => 'evt_slow'])->assertOk();

        $row = StripeEvent::query()->where('event_id', 'evt_slow')->sole();
        $this->assertSame(['processing', str_repeat('b', 32), null], [$row->status, $row->claim_token, $row->outcome]);
        $this->assertStringContainsString('gocha.payments.webhook_claim_lost', implode("\n", $log->getArrayCopy()));
        // The work itself is idempotent and was done.
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);

        // A handler that fails after losing its claim does not mark it failed either.
        $other = $this->order();
        $this->stripe->succeed($other->payment_intent_id);
        $this->stripe->beforeNext('retrievePaymentIntent', fn () => StripeEvent::query()
            ->where('event_id', 'evt_slow_fail')
            ->update(['claim_token' => str_repeat('c', 32), 'claimed_at' => now()]));
        $this->stripe->failNext('retrievePaymentIntent', new StripeGatewayException('api_connection_error', null, true));
        $this->paidEvent($other, ['id' => 'evt_slow_fail'])->assertStatus(500);
        $this->assertSame('processing', StripeEvent::query()->where('event_id', 'evt_slow_fail')->value('status'));
    }
}
