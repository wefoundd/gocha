<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\CommerceTransition;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Auth\AccountDeletionService;
use App\Services\Commerce\CommerceService;
use App\Support\CommerceReason;
use App\Support\OrderActor as A;
use App\Support\OrderStatus as S;
use App\Support\ReservationStatus as R;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

/**
 * Orders and reservations when an account or a business is deleted (3-10,
 * docs/design/orders.md section 9). Deletion is never refused (store rules);
 * nothing may be left open that nobody can move, and money taken is owed back.
 */
class CommerceDeletionTest extends TestCase
{
    use CommerceFixtures;
    use RefreshDatabase;

    private User $owner;

    private BusinessListing $shop;

    private CatalogItem $pizza;

    private CatalogItem $haircut;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        config([
            'orders.create_per_minute' => 1000,
            'orders.max_open_unpaid_per_customer' => 1000,
            'orders.max_pending_reservations_per_customer' => 1000,
            'orders.reservations.payment' => 'full',
        ]);
        $this->travelTo('2027-01-04 09:00:00');

        $this->owner = User::factory()->create();
        $this->shop = $this->listing($this->owner);
        $this->pizza = $this->product($this->shop, ['stock' => 10]);
        $this->haircut = $this->service($this->shop);
    }

    private function commerce(): CommerceService
    {
        return app(CommerceService::class);
    }

    private function order(User $customer, array $overrides = []): int
    {
        return $this->placeOrder($customer, $this->shop, [['itemId' => $this->pizza->id, 'quantity' => 1]], $overrides)
            ->assertCreated()->json('order.id');
    }

    /** @return array{0: int, 1: int} reservation id, payment order id */
    private function reservation(User $customer, string $time, bool $pay = true): array
    {
        $response = $this->actingAs($customer)->postJson("/api/businesses/{$this->shop->id}/reservations", [
            'idempotencyKey' => 'key-'.Str::random(12),
            'itemId' => $this->haircut->id,
            'startsAt' => now()->addDay()->setTimeFromTimeString($time)->toIso8601String(),
            'note' => 'Short at the back',
        ])->assertCreated();
        $orderId = $response->json('reservation.payment.orderId');
        if ($pay) {
            $this->pay($orderId);
        }

        return [$response->json('reservation.id'), $orderId];
    }

    private function ownerMove(string $kind, int $id, string $to): void
    {
        $this->actingAs($this->owner)
            ->postJson("/api/businesses/mine/{$this->shop->id}/{$kind}/{$id}/transition", ['to' => $to])
            ->assertOk();
    }

    private function lastTrail(string $subject, int $id): CommerceTransition
    {
        return CommerceTransition::query()
            ->where('subject_type', $subject)
            ->where('subject_id', $id)
            ->orderByDesc('id')
            ->firstOrFail();
    }

    // ---- The business owner deletes their account ------------------------

    public function test_an_owner_deleting_their_account_cancels_everything_open_and_refunds_what_was_paid(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $cara = User::factory()->create();

        $awaiting = $this->order($alice);
        $draft = $this->order($alice, ['draft' => true]);
        $paid = $this->order($bob);
        $this->pay($paid);
        $this->ownerMove('orders', $paid, S::RECEIVED);
        $delivered = $this->order($bob, ['fulfilment' => 'delivery', 'address' => '1 Main St']);
        $this->pay($delivered);
        foreach ([S::RECEIVED, S::PREPARING, S::OUT_FOR_DELIVERY, S::DELIVERED] as $to) {
            $this->ownerMove('orders', $delivered, $to);
        }
        [$confirmed, $confirmedPayment] = $this->reservation($cara, '10:00');
        $this->ownerMove('reservations', $confirmed, R::CONFIRMED);
        [$requested, $requestedPayment] = $this->reservation($cara, '12:00', pay: false);
        $this->assertSame(6, $this->stock($this->pizza));

        app(AccountDeletionService::class)->delete($this->owner);

        $this->assertNull(BusinessListing::query()->find($this->shop->id));

        // Every order: cancelled by the system, refund asked for where money was taken.
        foreach ([$awaiting => false, $draft => false, $paid => true] as $id => $refund) {
            $order = Order::query()->findOrFail($id);
            $this->assertSame(S::CANCELLED, $order->status, "order {$id}");
            $this->assertNull($order->business_listing_id);
            $this->assertSame($refund, $order->needsRefund(), "order {$id}");
            $trail = $this->lastTrail(CommerceTransition::ORDER, $id);
            $this->assertSame([A::SYSTEM, null, S::CANCELLED, CommerceReason::BUSINESS_DELETED], [
                $trail->actor, $trail->actor_user_id, $trail->to_status, $trail->reason,
            ]);
        }
        // A finished order is a record and stays as it was.
        $this->assertSame(S::DELIVERED, Order::query()->findOrFail($delivered)->status);
        $this->assertFalse(Order::query()->findOrFail($delivered)->needsRefund());

        // Reservations: cancelled, the paid one refunded, the unpaid payment closed.
        $this->assertSame(R::CANCELLED, Reservation::query()->findOrFail($confirmed)->status);
        $this->assertSame(R::CANCELLED, Reservation::query()->findOrFail($requested)->status);
        $this->assertSame([S::CANCELLED, true], [
            Order::query()->findOrFail($confirmedPayment)->status, Order::query()->findOrFail($confirmedPayment)->needsRefund(),
        ]);
        $this->assertSame([S::CANCELLED, false], [
            Order::query()->findOrFail($requestedPayment)->status, Order::query()->findOrFail($requestedPayment)->needsRefund(),
        ]);
        $trail = $this->lastTrail(CommerceTransition::RESERVATION, $confirmed);
        $this->assertSame([A::SYSTEM, R::CONFIRMED, CommerceReason::BUSINESS_DELETED], [
            $trail->actor, $trail->from_status, $trail->reason,
        ]);

        // Nothing stranded: no open order or reservation is left without its business.
        $this->assertSame(0, Order::query()->whereNull('business_listing_id')->whereIn('status', S::open())->count());
        $this->assertSame(0, Reservation::query()->whereNull('business_listing_id')->whereIn('status', R::holdingSlot())->count());

        // The customers still see their orders, and cannot move them.
        $this->actingAs($alice)->getJson("/api/orders/{$awaiting}")->assertOk()
            ->assertJsonPath('order.status', S::CANCELLED)
            ->assertJsonPath('order.nextStatuses', []);

        // The payment for the open order arrives after all: recorded, owed back, never `paid`.
        $late = $this->pay($awaiting);
        $this->assertSame(S::CANCELLED, $late->status);
        $this->assertTrue($late->needsRefund());
        $this->assertSame(0, CommerceTransition::query()->where('subject_id', $awaiting)->where('to_status', S::PAID)->count());
    }

    public function test_a_payment_for_a_business_that_is_gone_is_refunded_never_marked_paid(): void
    {
        $alice = User::factory()->create();
        $id = $this->order($alice);

        // Removed without the settling step (an older deletion, or a direct delete).
        BusinessListing::query()->whereKey($this->shop->id)->delete();
        $this->assertSame(S::AWAITING_PAYMENT, Order::query()->findOrFail($id)->status);

        $order = $this->pay($id);
        $this->assertSame(S::CANCELLED, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertTrue($order->needsRefund());
        $this->assertSame(0, CommerceTransition::query()->where('subject_id', $id)->where('to_status', S::PAID)->count());
        $this->assertSame(1, CommerceTransition::query()->where('subject_id', $id)->where('reason', CommerceReason::LATE_PAYMENT)->count());

        // Delivered again: nothing more.
        $this->pay($id);
        $this->assertSame(1, CommerceTransition::query()->where('subject_id', $id)->where('reason', CommerceReason::LATE_PAYMENT)->count());
        $this->assertSame(S::REFUNDED, $this->commerce()->markOrderRefunded($id)->status);
    }

    public function test_an_owner_deleting_one_business_settles_its_orders_too(): void
    {
        $alice = User::factory()->create();
        $paid = $this->order($alice);
        $this->pay($paid);
        [$reservation] = $this->reservation($alice, '10:00');

        $this->actingAs($this->owner)->deleteJson("/api/businesses/mine/{$this->shop->id}")->assertOk();

        $this->assertSame(S::CANCELLED, Order::query()->findOrFail($paid)->status);
        $this->assertTrue(Order::query()->findOrFail($paid)->needsRefund());
        $this->assertSame(R::CANCELLED, Reservation::query()->findOrFail($reservation)->status);
        $this->assertSame(CommerceReason::BUSINESS_DELETED, $this->lastTrail(CommerceTransition::ORDER, $paid)->reason);
    }

    // ---- The customer deletes their account ------------------------------

    public function test_a_customer_deleting_their_account_cancels_what_is_unpaid_and_keeps_deliveries_going(): void
    {
        $alice = User::factory()->create();
        $delivery = ['fulfilment' => 'delivery', 'address' => '1 Main St', 'note' => 'Ring twice'];

        $draft = $this->order($alice, ['draft' => true] + $delivery);
        $awaiting = $this->order($alice, $delivery);
        $inKitchen = $this->order($alice, $delivery);
        $this->pay($inKitchen);
        $this->ownerMove('orders', $inKitchen, S::RECEIVED);
        $justPaid = $this->order($alice, $delivery);
        $this->pay($justPaid);
        $done = $this->order($alice, $delivery);
        $this->pay($done);
        foreach ([S::RECEIVED, S::PREPARING, S::OUT_FOR_DELIVERY, S::DELIVERED] as $to) {
            $this->ownerMove('orders', $done, $to);
        }
        [$confirmed, $confirmedPayment] = $this->reservation($alice, '10:00');
        $this->ownerMove('reservations', $confirmed, R::CONFIRMED);
        [$requested] = $this->reservation($alice, '12:00', pay: false);
        $this->assertSame(5, $this->stock($this->pizza));

        app(AccountDeletionService::class)->delete($alice);

        // Unpaid orders: cancelled by the system, stock back, nothing typed kept.
        foreach ([$draft, $awaiting] as $id) {
            $order = Order::query()->findOrFail($id);
            $this->assertSame([S::CANCELLED, false, null, null], [
                $order->status, $order->needsRefund(), $order->delivery_address, $order->customer_note,
            ]);
            $trail = $this->lastTrail(CommerceTransition::ORDER, $id);
            $this->assertSame([A::SYSTEM, CommerceReason::CUSTOMER_DELETED], [$trail->actor, $trail->reason]);
        }
        $this->assertSame(7, $this->stock($this->pizza));

        // Open reservations: cancelled, the paid one refunded, the note gone.
        foreach ([$confirmed, $requested] as $id) {
            $reservation = Reservation::query()->findOrFail($id);
            $this->assertSame([R::CANCELLED, null, null], [$reservation->status, $reservation->customer_note, $reservation->customer_user_id]);
            $this->assertSame(CommerceReason::CUSTOMER_DELETED, $this->lastTrail(CommerceTransition::RESERVATION, $id)->reason);
        }
        $this->assertTrue(Order::query()->findOrFail($confirmedPayment)->needsRefund());

        // A finished order: the address goes now.
        $this->assertNull(Order::query()->findOrFail($done)->delivery_address);
        $this->assertNull(Order::query()->findOrFail($done)->customer_note);

        // Paid orders being fulfilled: the business still needs where to deliver.
        foreach ([$inKitchen, $justPaid] as $id) {
            $order = Order::query()->findOrFail($id);
            $this->assertNull($order->customer_user_id);
            $this->assertSame(['1 Main St', 'Ring twice'], [$order->delivery_address, $order->customer_note]);
        }
        $this->assertSame(S::RECEIVED, Order::query()->findOrFail($inKitchen)->status);
        $this->assertSame(S::PAID, Order::query()->findOrFail($justPaid)->status);

        // ... until it is delivered.
        foreach ([S::PREPARING, S::OUT_FOR_DELIVERY] as $to) {
            $this->ownerMove('orders', $inKitchen, $to);
        }
        $this->assertSame('1 Main St', Order::query()->findOrFail($inKitchen)->delivery_address);
        $this->ownerMove('orders', $inKitchen, S::DELIVERED);
        $this->assertSame([null, null], [
            Order::query()->findOrFail($inKitchen)->delivery_address, Order::query()->findOrFail($inKitchen)->customer_note,
        ]);

        // ... or cancelled (with the refund).
        $this->ownerMove('orders', $justPaid, S::CANCELLED);
        $order = Order::query()->findOrFail($justPaid);
        $this->assertSame([S::CANCELLED, true, null], [$order->status, $order->needsRefund(), $order->delivery_address]);
    }

    public function test_a_deleted_customers_paid_order_is_scrubbed_when_a_refund_closes_it(): void
    {
        $alice = User::factory()->create();
        $id = $this->order($alice, ['fulfilment' => 'delivery', 'address' => '1 Main St']);
        $this->pay($id);

        app(AccountDeletionService::class)->delete($alice);
        $this->assertSame('1 Main St', Order::query()->findOrFail($id)->delivery_address);

        // Refunded outside the app (3-14 webhook): terminal, so the address goes.
        $this->commerce()->markOrderRefunded($id);
        $this->assertSame([S::REFUNDED, null], [
            Order::query()->findOrFail($id)->status, Order::query()->findOrFail($id)->delivery_address,
        ]);
    }
}
