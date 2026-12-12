<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\PaymentLedgerEntry;
use App\Models\PaymentReconciliationIssue;
use App\Models\User;
use App\Services\Payments\StripeGatewayException;
use App\Support\OrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\Support\CommerceFixtures;
use Tests\Support\PaymentFixtures;
use Tests\TestCase;

/**
 * `gocha:payments-reconcile` (3-14, docs/design/payments-stripe.md section
 * 10): the ledger equals Stripe, what does not is reported by id, and a
 * second run changes nothing.
 */
class PaymentReconcileTest extends TestCase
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
        // Noon UTC "yesterday": inside the window the job checks.
        $this->travelTo(now('UTC')->subDay()->setTime(12, 0));
        $this->owner = User::factory()->create();
        $this->customer = User::factory()->create();
        $this->shop = $this->listing($this->owner);
        $this->acct = $this->connect($this->shop)->stripe_account_id;
        $this->pizza = $this->product($this->shop);
    }

    private function paid(): Order
    {
        return $this->payAtStripe($this->orderWithIntent($this->customer, $this->shop, $this->pizza));
    }

    private function reconcile(): void
    {
        $this->artisan('gocha:payments-reconcile')->assertSuccessful();
    }

    /** @return list<string> */
    private function issues(): array
    {
        return PaymentReconciliationIssue::query()->orderBy('id')->pluck('type')->all();
    }

    public function test_a_clean_ledger_reconciles_with_no_issue_and_a_second_run_changes_nothing(): void
    {
        $order = $this->paid();
        $refundId = $this->stripe->dashboardRefund($order->payment_intent_id, 500);
        $this->connectEvent('refund.created', $refundId, $this->acct)->assertOk();
        $this->travelBack();

        $this->reconcile();

        $this->assertSame([], $this->issues());
        $this->assertSame(2, PaymentLedgerEntry::query()->count());
        $this->assertSame(2, PaymentLedgerEntry::query()->whereNotNull('reconciled_at')->count());

        $before = PaymentLedgerEntry::query()->orderBy('id')->get()->map->only(['id', 'gross_minor', 'net_minor', 'gocha_fee_minor', 'stripe_fee_minor'])->all();
        $this->reconcile();
        $this->assertSame($before, PaymentLedgerEntry::query()->orderBy('id')->get()->map->only(['id', 'gross_minor', 'net_minor', 'gocha_fee_minor', 'stripe_fee_minor'])->all());
        $this->assertSame([], $this->issues());

        // To the cent: the ledger's sums are Stripe's sums.
        $stripe = collect($this->stripe->transactions);
        $this->assertSame((int) $stripe->sum('amount'), (int) PaymentLedgerEntry::query()->sum('gross_minor'));
        $this->assertSame((int) $stripe->sum('net'), (int) PaymentLedgerEntry::query()->sum('net_minor'));
        $this->assertSame((int) $stripe->sum('fee'), (int) PaymentLedgerEntry::query()->sum('gocha_fee_minor') + (int) PaymentLedgerEntry::query()->sum('stripe_fee_minor'));
    }

    public function test_a_missing_row_is_added_from_stripe(): void
    {
        $order = $this->paid();
        // The refund's webhook was lost: Stripe has a balance transaction we never saw.
        $refundId = $this->stripe->dashboardRefund($order->payment_intent_id, 1250);
        // And the sale's ledger row was never written.
        PaymentLedgerEntry::query()->delete();
        $this->travelBack();

        $this->reconcile();

        $rows = PaymentLedgerEntry::query()->orderBy('gross_minor')->get();
        $this->assertSame([['refund', -1250, $order->id], ['charge', 1250, $order->id]], $rows->map(fn ($r) => [$r->entry_type, $r->gross_minor, $r->order_id])->all());
        // The lost refund was read from Stripe, recorded and settled.
        $this->assertSame([$refundId, 'succeeded'], [OrderRefund::query()->sole()->stripe_refund_id, OrderRefund::query()->sole()->status]);
        $this->assertSame(OrderStatus::REFUNDED, $order->fresh()->status);
        $this->assertSame([], $this->issues());

        $this->reconcile();
        $this->assertSame(2, PaymentLedgerEntry::query()->count());
    }

    public function test_a_wrong_amount_is_reported_and_never_overwritten(): void
    {
        $order = $this->paid();
        PaymentLedgerEntry::query()->update(['gross_minor' => 1200]);
        $this->travelBack();

        $this->reconcile();
        $this->reconcile();

        $this->assertSame(1200, PaymentLedgerEntry::query()->sole()->gross_minor, 'The job reports; it does not rewrite money');
        $this->assertEqualsCanonicalizing(['ledger_amount_mismatch', 'charge_amount_mismatch'], $this->issues());
        $issue = PaymentReconciliationIssue::query()->where('type', 'ledger_amount_mismatch')->sole();
        $this->assertSame([$order->id, $this->acct, 1250], [$issue->order_id, $issue->stripe_account_id, $issue->details['stripeGross']]);
        $this->assertTrue($issue->last_seen_at->gte($issue->first_seen_at));
    }

    public function test_a_payment_stripe_has_and_gocha_does_not_is_reported_and_the_order_is_not_changed(): void
    {
        // Paid at Stripe; the webhook never came.
        $order = $this->orderWithIntent($this->customer, $this->shop, $this->pizza);
        $this->stripe->succeed($order->payment_intent_id);
        // A paid order whose charge Stripe does not show (a ledger row for nothing).
        $ghost = $this->paid();
        unset($this->stripe->transactions[PaymentLedgerEntry::query()->where('order_id', $ghost->id)->value('stripe_balance_transaction_id')]);
        // Something the business sold outside Gocha on the same Stripe account: not ours, not an issue.
        $this->stripe->transactions['txn_foreign'] = [
            'id' => 'txn_foreign', 'account' => $this->acct, 'type' => 'charge', 'amount' => 9900, 'fee' => 300, 'net' => 9600,
            'currency' => 'USD', 'created' => now()->getTimestamp(), 'source' => 'ch_foreign',
            'fee_details' => [['type' => 'stripe_fee', 'amount' => 300]], 'source_metadata' => [], 'source_payment_intent' => 'pi_foreign',
        ];
        $this->travelBack();

        $this->reconcile();

        $this->assertEqualsCanonicalizing(['paid_at_stripe_not_in_gocha', 'ledger_row_not_at_stripe'], $this->issues());
        $this->assertSame($order->id, PaymentReconciliationIssue::query()->where('type', 'paid_at_stripe_not_in_gocha')->sole()->order_id);
        $this->assertSame($ghost->id, PaymentReconciliationIssue::query()->where('type', 'ledger_row_not_at_stripe')->sole()->order_id);
        // Reconciliation never marks an order paid: that is the webhook's.
        $this->assertSame(OrderStatus::AWAITING_PAYMENT, $order->fresh()->status);
        $this->assertSame(0, PaymentLedgerEntry::query()->where('stripe_balance_transaction_id', 'txn_foreign')->count());
    }

    public function test_a_refund_that_was_asked_for_and_never_sent_is_sent(): void
    {
        $order = $this->paid();
        config(['payments.refunds_paused' => true]);
        $this->actingAs($this->owner)->postJson("/api/businesses/mine/{$this->shop->id}/orders/{$order->id}/transition", ['to' => 'cancelled'])->assertOk();
        config(['payments.refunds_paused' => false]);
        $this->assertSame([], $this->stripe->callsTo('createRefund'));
        $this->travelBack();

        $this->reconcile();
        $this->reconcile();

        $this->assertCount(1, $this->stripe->callsTo('createRefund'));
        $this->assertSame(OrderStatus::REFUNDED, $order->fresh()->status);
    }

    public function test_the_platform_fee_is_checked_and_an_unreachable_account_is_an_issue_not_a_crash(): void
    {
        $order = $this->paid();
        $this->stripe->fees[$order->application_fee_id]['amount'] = 20;
        $this->stripe->failNext('listBalanceTransactions', new StripeGatewayException('api_connection_error', null, true));
        $this->travelBack();

        $this->reconcile();

        $this->assertEqualsCanonicalizing(['account_unreachable', 'application_fee_mismatch'], $this->issues());
        // MySQL's JSON type returns object keys in its own order: compare by key.
        $this->assertSame(Arr::sortRecursive(['expectedMinor' => 13, 'actualMinor' => 20, 'ledgerMinor' => 13]), Arr::sortRecursive(PaymentReconciliationIssue::query()->where('type', 'application_fee_mismatch')->sole()->details));

        // Without a Stripe key the command does nothing at all.
        config(['payments.stripe.secret_key' => null]);
        $calls = count($this->stripe->calls);
        $this->reconcile();
        $this->assertCount($calls, $this->stripe->calls);
    }
}
