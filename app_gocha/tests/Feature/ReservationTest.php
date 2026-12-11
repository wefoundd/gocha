<?php

namespace Tests\Feature;

use App\Exceptions\OrderException;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\CommerceTransition;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Business\CatalogService;
use App\Services\Commerce\CommerceService;
use App\Support\OrderActor as A;
use App\Support\OrderStatus;
use App\Support\ReservationStatus as S;
use App\Support\ReservationTransitions;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

/**
 * Reservations (3-10, docs/design/orders.md): the state machine, who may do
 * what, slot capacity, free and paid bookings, expiry and idempotent creation.
 */
class ReservationTest extends TestCase
{
    use CommerceFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $customer;

    private BusinessListing $salon;

    private CatalogItem $haircut;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'orders.create_per_minute' => 1000,
            'orders.max_pending_reservations_per_customer' => 1000,
            'orders.reservations.capacity_per_service' => 1,
            'orders.reservations.payment' => 'none',
        ]);
        $this->travelTo('2027-01-04 09:00:00');

        $this->owner = User::factory()->create();
        $this->customer = User::factory()->create();
        $this->salon = $this->listing($this->owner);
        $this->haircut = $this->service($this->salon);
    }

    private function commerce(): CommerceService
    {
        return app(CommerceService::class);
    }

    private function at(string $time): CarbonInterface
    {
        return now()->addDay()->setTimeFromTimeString($time);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function book(User $customer, CatalogItem $item, CarbonInterface $startsAt, array $overrides = []): TestResponse
    {
        return $this->actingAs($customer)->postJson("/api/businesses/{$item->business_listing_id}/reservations", array_merge([
            'idempotencyKey' => 'key-'.Str::random(12),
            'itemId' => $item->id,
            'startsAt' => $startsAt->toIso8601String(),
            'partySize' => 2,
        ], $overrides));
    }

    private function businessMove(int $reservationId, string $to, array $extra = []): TestResponse
    {
        return $this->actingAs($this->owner)->postJson(
            "/api/businesses/mine/{$this->salon->id}/reservations/{$reservationId}/transition",
            array_merge(['to' => $to], $extra),
        );
    }

    /** A reservation put straight into a status, already started so every step is open. */
    private function reservationIn(string $status): Reservation
    {
        return Reservation::query()->create([
            'business_listing_id' => $this->salon->id,
            'business_name' => $this->salon->name,
            'customer_user_id' => $this->customer->id,
            'catalog_item_id' => $this->haircut->id,
            'service_name' => 'Haircut',
            'duration_minutes' => 60,
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->subHour(),
            'status' => $status,
            'currency' => 'USD',
            'idempotency_key' => 'key-'.Str::random(12),
            'request_hash' => str_repeat('0', 64),
        ]);
    }

    // ---- The transition table -------------------------------------------

    public function test_the_transition_table_is_exactly_this(): void
    {
        $allowed = [
            [S::REQUESTED, S::CONFIRMED, A::BUSINESS],
            [S::REQUESTED, S::DECLINED, A::BUSINESS],
            [S::REQUESTED, S::CANCELLED, A::CUSTOMER],
            [S::REQUESTED, S::CANCELLED, A::SYSTEM],
            [S::CONFIRMED, S::COMPLETED, A::BUSINESS],
            [S::CONFIRMED, S::NO_SHOW, A::BUSINESS],
            [S::CONFIRMED, S::CANCELLED, A::CUSTOMER],
            [S::CONFIRMED, S::CANCELLED, A::BUSINESS],
            [S::CONFIRMED, S::CANCELLED, A::SYSTEM],
        ];

        foreach (S::all() as $from) {
            foreach (S::all() as $to) {
                foreach ([A::CUSTOMER, A::BUSINESS, A::SYSTEM] as $actor) {
                    $this->assertSame(
                        in_array([$from, $to, $actor], $allowed, true),
                        ReservationTransitions::allows($from, $to, $actor),
                        "{$from} -> {$to} by {$actor}",
                    );
                }
            }
        }
    }

    public function test_moves_allowed_and_refused_from_every_status(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        $business = [
            S::REQUESTED => [S::CONFIRMED, S::DECLINED],
            S::CONFIRMED => [S::COMPLETED, S::NO_SHOW, S::CANCELLED],
            S::DECLINED => [],
            S::COMPLETED => [],
            S::NO_SHOW => [],
            S::CANCELLED => [],
        ];

        foreach ($business as $from => $allowed) {
            foreach (ReservationTransitions::businessTargets() as $to) {
                $reservation = $this->reservationIn($from);
                $response = $this->businessMove($reservation->id, $to);

                if (in_array($to, $allowed, true)) {
                    $response->assertOk()->assertJsonPath('reservation.status', $to);

                    continue;
                }
                $response->assertStatus(409)
                    ->assertJsonPath('code', $to === $from ? 'ALREADY_IN_STATUS' : 'INVALID_TRANSITION')
                    ->assertJsonPath('status', $from);
                $this->assertSame($from, $reservation->fresh()->status, "{$from} -> {$to}");
                $this->assertSame(0, CommerceTransition::query()->where('subject_id', $reservation->id)->count());
            }

            // The customer's only move is to cancel (here: a booking that has not started).
            $reservation = $this->reservationIn($from);
            $reservation->forceFill(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)])->save();
            $cancel = $this->actingAs($this->customer)->postJson("/api/reservations/{$reservation->id}/cancel");
            if (in_array($from, [S::REQUESTED, S::CONFIRMED], true)) {
                $cancel->assertOk()->assertJsonPath('reservation.status', S::CANCELLED);
            } else {
                $cancel->assertStatus(409)
                    ->assertJsonPath('code', $from === S::CANCELLED ? 'ALREADY_IN_STATUS' : 'INVALID_TRANSITION');
                $this->assertSame($from, $reservation->fresh()->status);
            }
        }

        // Not a status a business may ask for.
        $reservation = $this->reservationIn(S::CONFIRMED);
        foreach ([S::REQUESTED, 'paid', 'nonsense'] as $to) {
            $this->businessMove($reservation->id, $to)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');
        }
    }

    public function test_the_clock_guards_done_no_show_and_late_cancels(): void
    {
        $id = $this->book($this->customer, $this->haircut, $this->at('10:00'))->assertCreated()->json('reservation.id');
        $this->businessMove($id, S::CONFIRMED)->assertOk()
            ->assertJsonPath('reservation.nextStatuses', [S::CANCELLED]);

        // It has not started: it cannot be done or a no-show yet.
        foreach ([S::COMPLETED, S::NO_SHOW] as $to) {
            $this->businessMove($id, $to)->assertStatus(422)->assertJsonPath('code', 'TOO_EARLY');
        }

        // Once it started the customer can no longer cancel it.
        $this->travelTo($this->at('10:05'));
        $this->actingAs($this->customer)->getJson("/api/reservations/{$id}")->assertOk()
            ->assertJsonPath('reservation.canCancel', false);
        $this->actingAs($this->customer)->postJson("/api/reservations/{$id}/cancel")
            ->assertStatus(409)->assertJsonPath('code', 'TOO_LATE');
        $this->businessMove($id, S::NO_SHOW)->assertOk()->assertJsonPath('reservation.status', S::NO_SHOW);
    }

    // ---- Who may do what -------------------------------------------------

    public function test_who_may_reserve_and_reach_a_reservation(): void
    {
        $at = $this->at('10:00');
        $pizza = $this->product($this->salon);

        $this->postJson("/api/businesses/{$this->salon->id}/reservations", [])->assertUnauthorized();
        $this->book($this->owner, $this->haircut, $at)->assertForbidden();

        $hiddenSalon = $this->listing(User::factory()->create(), 'pending_review');
        $this->book($this->customer, $this->service($hiddenSalon), $at)->assertNotFound();

        $blocked = User::factory()->create();
        UserBlock::query()->create(['blocker_user_id' => $this->owner->id, 'blocked_user_id' => $blocked->id]);
        $this->book($blocked, $this->haircut, $at)->assertForbidden();

        // Only an available service of this business, at a time in the future.
        $this->book($this->customer, $pizza, $at)->assertStatus(422)->assertJsonPath('code', 'ITEM_NOT_BOOKABLE');
        $elsewhere = $this->service($this->listing(User::factory()->create()));
        $this->actingAs($this->customer)->postJson("/api/businesses/{$this->salon->id}/reservations", [
            'idempotencyKey' => 'key-12345678', 'itemId' => $elsewhere->id, 'startsAt' => $at->toIso8601String(),
        ])->assertStatus(409)->assertJsonPath('code', 'ITEM_UNAVAILABLE');
        $off = $this->service($this->salon, ['is_available' => false]);
        $this->book($this->customer, $off, $at)->assertStatus(409)->assertJsonPath('code', 'ITEM_UNAVAILABLE');
        $this->book($this->customer, $this->haircut, now()->subHour())->assertStatus(422);
        $this->book($this->customer, $this->haircut, now()->addYears(2))->assertStatus(422);
        $this->book($this->customer, $this->haircut, $at, ['startsAt' => 'tomorrow at ten'])->assertStatus(422);
        $this->book($this->customer, $this->haircut, $at, ['partySize' => 0])->assertStatus(422);
        $this->assertSame(0, Reservation::query()->count());

        $id = $this->book($this->customer, $this->haircut, $at, ['note' => 'Window seat'])
            ->assertCreated()
            ->assertJsonPath('reservation.status', S::REQUESTED)
            ->assertJsonPath('reservation.partySize', 2)
            ->assertJsonPath('reservation.durationMinutes', 60)
            ->assertJsonPath('reservation.paymentMode', 'none')
            ->assertJsonPath('reservation.payment', null)
            ->json('reservation.id');

        $stranger = User::factory()->create();
        $otherOwner = User::factory()->create();
        $otherSalon = $this->listing($otherOwner);
        $base = "/api/businesses/mine/{$this->salon->id}/reservations";

        foreach ([$stranger, $this->owner] as $user) {
            $this->actingAs($user)->getJson("/api/reservations/{$id}")->assertForbidden();
            $this->actingAs($user)->postJson("/api/reservations/{$id}/cancel")->assertForbidden();
            $this->actingAs($user)->getJson('/api/reservations')->assertOk()->assertJsonCount(0, 'reservations');
        }
        foreach ([$stranger, $this->customer, $otherOwner] as $user) {
            $this->actingAs($user)->getJson($base)->assertForbidden();
            $this->actingAs($user)->getJson("{$base}/{$id}")->assertForbidden();
            $this->actingAs($user)->postJson("{$base}/{$id}/transition", ['to' => S::CONFIRMED])->assertForbidden();
        }
        $this->actingAs($otherOwner)
            ->postJson("/api/businesses/mine/{$otherSalon->id}/reservations/{$id}/transition", ['to' => S::CONFIRMED])
            ->assertNotFound();
        $this->assertSame(S::REQUESTED, Reservation::query()->findOrFail($id)->status);

        $this->actingAs($this->customer)->getJson('/api/reservations')->assertOk()->assertJsonPath('reservations.0.id', $id);
        $this->actingAs($this->owner)->getJson($base)->assertOk()->assertJsonPath('reservations.0.id', $id);
        $this->actingAs($this->owner)->getJson("{$base}/{$id}")->assertOk()
            ->assertJsonPath('reservation.nextStatuses', [S::CONFIRMED, S::DECLINED]);

        $reservation = Reservation::query()->findOrFail($id);
        foreach ([
            fn () => $this->commerce()->cancelReservationAsCustomer($reservation, $stranger),
            fn () => $this->commerce()->transitionReservationAsBusiness($reservation, $otherOwner, S::CONFIRMED),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected FORBIDDEN.');
            } catch (OrderException $e) {
                $this->assertSame('FORBIDDEN', $e->errorCode);
            }
        }
    }

    // ---- Slot capacity ---------------------------------------------------

    public function test_a_slot_cannot_be_double_booked(): void
    {
        $bob = User::factory()->create();
        $massage = $this->service($this->salon, ['name' => 'Massage', 'duration_minutes' => 90]);

        $first = $this->book($this->customer, $this->haircut, $this->at('10:00'))->assertCreated()->json('reservation.id');

        // 10:00 to 11:00 is taken: anything that overlaps it is refused.
        foreach (['10:00', '09:30', '10:59', '09:01'] as $time) {
            $this->book($bob, $this->haircut, $this->at($time))
                ->assertStatus(409)->assertJsonPath('code', 'SLOT_FULL');
        }
        $this->assertSame(1, Reservation::query()->count());

        // Touching it is fine, and another service has its own slots.
        $this->book($bob, $this->haircut, $this->at('11:00'))->assertCreated();
        $this->book($bob, $this->haircut, $this->at('09:00'))->assertCreated();
        $this->book($bob, $massage, $this->at('10:00'))->assertCreated();

        // A cancelled or declined booking frees its slot.
        $this->actingAs($this->customer)->postJson("/api/reservations/{$first}/cancel")->assertOk();
        $second = $this->book($bob, $this->haircut, $this->at('10:00'))->assertCreated()->json('reservation.id');
        $this->book($this->customer, $this->haircut, $this->at('10:00'))->assertStatus(409);
        $this->businessMove($second, S::DECLINED)->assertOk();
        $third = $this->book($this->customer, $this->haircut, $this->at('10:00'))->assertCreated()->json('reservation.id');

        // A confirmed one still holds it.
        $this->businessMove($third, S::CONFIRMED)->assertOk();
        $this->book($bob, $this->haircut, $this->at('10:30'))->assertStatus(409)->assertJsonPath('code', 'SLOT_FULL');
    }

    public function test_capacity_counts_bookings_that_overlap_each_other(): void
    {
        config(['orders.reservations.capacity_per_service' => 2]);
        $table = $this->service($this->salon, ['name' => 'Table', 'duration_minutes' => 120]);
        $guest = fn () => User::factory()->create();

        $this->book($guest(), $table, $this->at('10:00'))->assertCreated();   // 10-12
        $this->book($guest(), $table, $this->at('12:00'))->assertCreated();   // 12-14
        // 11-13 overlaps both, but never more than one at a time: it fits.
        $this->book($guest(), $table, $this->at('11:00'))->assertCreated();
        // Now 11-12 and 12-13 both hold two.
        $this->book($guest(), $table, $this->at('11:30'))->assertStatus(409)->assertJsonPath('code', 'SLOT_FULL');
        $this->book($guest(), $table, $this->at('10:00'))->assertStatus(409);
        $this->book($guest(), $table, $this->at('13:00'))->assertCreated();   // 13-15: only 12-14 is there at 13-14
        $this->book($guest(), $table, $this->at('08:00'))->assertCreated();   // 8-10 touches, does not overlap

        $this->assertSame(5, Reservation::query()->count());
    }

    public function test_the_overlap_search_reaches_back_exactly_one_longest_service(): void
    {
        config(['catalog.limits.max_duration_minutes' => 120]);
        $bob = User::factory()->create();
        $treatment = $this->service($this->salon, ['name' => 'Treatment', 'duration_minutes' => 120]);

        // 08:01 to 10:01, booked while the treatment took two hours.
        $this->book($this->customer, $treatment, $this->at('08:01'))->assertCreated();
        // The owner shortens it to 30 minutes; the booking keeps its two hours.
        app(CatalogService::class)->update($treatment->fresh(), ['durationMinutes' => 30]);

        // 10:00 starts 119 minutes after it: inside the window, one minute of overlap.
        $this->book($bob, $treatment, $this->at('10:00'))->assertStatus(409)->assertJsonPath('code', 'SLOT_FULL');
        // 10:01 touches its end: free.
        $this->book($bob, $treatment, $this->at('10:01'))->assertCreated();

        // A booking that starts exactly one longest service before ends where the new one starts.
        $massage = $this->service($this->salon, ['name' => 'Long massage', 'duration_minutes' => 120]);
        $this->book($this->customer, $massage, $this->at('13:00'))->assertCreated();   // 13:00 to 15:00
        $this->book($bob, $massage, $this->at('15:00'))->assertCreated();
        $this->book($bob, $massage, $this->at('14:59'))->assertStatus(409);
    }

    public function test_reservation_keys_that_differ_only_in_case_are_two_keys(): void
    {
        $first = $this->book($this->customer, $this->haircut, $this->at('10:00'), ['idempotencyKey' => 'Booking-Key-01'])
            ->assertCreated()->json('reservation.id');
        $second = $this->book($this->customer, $this->haircut, $this->at('12:00'), ['idempotencyKey' => 'booking-key-01'])
            ->assertCreated()->json('reservation.id');
        $this->assertNotSame($first, $second);
    }

    // ---- Free and paid (PLAN Q12) ---------------------------------------

    public function test_a_free_reservation_runs_without_a_payment(): void
    {
        $id = $this->book($this->customer, $this->haircut, $this->at('10:00'))->assertCreated()
            ->assertJsonPath('reservation.priceMinor', 3000)
            ->json('reservation.id');
        $this->assertSame(0, Order::query()->count());

        $this->businessMove($id, S::CONFIRMED)->assertOk();
        // A second tap on a stale card.
        $this->businessMove($id, S::CONFIRMED)->assertStatus(409)->assertJsonPath('code', 'ALREADY_IN_STATUS');
        $this->businessMove($id, S::DECLINED)->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');

        $this->travelTo($this->at('11:00'));
        $this->businessMove($id, S::COMPLETED)->assertOk();

        $trail = CommerceTransition::query()
            ->where('subject_type', CommerceTransition::RESERVATION)
            ->where('subject_id', $id)
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => [$row->actor, $row->actor_user_id, $row->from_status, $row->to_status])
            ->all();
        $this->assertSame([
            [A::CUSTOMER, $this->customer->id, null, S::REQUESTED],
            [A::BUSINESS, $this->owner->id, S::REQUESTED, S::CONFIRMED],
            [A::BUSINESS, $this->owner->id, S::CONFIRMED, S::COMPLETED],
        ], $trail);

        // A later edit of the service does not change the booking.
        app(CatalogService::class)->update($this->haircut->fresh(), [
            'name' => 'Deluxe cut', 'priceMinor' => 9000, 'durationMinutes' => 30,
        ]);
        $this->actingAs($this->customer)->getJson("/api/reservations/{$id}")->assertOk()
            ->assertJsonPath('reservation.serviceName', 'Haircut')
            ->assertJsonPath('reservation.priceMinor', 3000)
            ->assertJsonPath('reservation.durationMinutes', 60)
            ->assertJsonCount(3, 'reservation.history');
    }

    public function test_a_paid_reservation_follows_its_order(): void
    {
        config(['orders.reservations.payment' => 'full']);

        $response = $this->book($this->customer, $this->haircut, $this->at('10:00'))->assertCreated()
            ->assertJsonPath('reservation.paymentMode', 'full')
            ->assertJsonPath('reservation.payment.status', OrderStatus::AWAITING_PAYMENT)
            ->assertJsonPath('reservation.payment.totalMinor', 3000);
        $id = $response->json('reservation.id');
        $orderId = $response->json('reservation.payment.orderId');

        $order = Order::query()->with('lines')->findOrFail($orderId);
        $this->assertSame(['reservation', 3000, 'USD', null], [$order->kind, $order->total_minor, $order->currency, $order->fee_minor]);
        $this->assertSame(['Haircut', 3000, 1, 60], [
            $order->lines[0]->name, $order->lines[0]->line_total_minor, $order->lines[0]->quantity, $order->lines[0]->duration_minutes,
        ]);

        // The customer sees the payment as an order, but it moves only through the reservation.
        $this->actingAs($this->customer)->getJson("/api/orders/{$orderId}")->assertOk()
            ->assertJsonPath('order.reservationId', $id)
            ->assertJsonPath('order.nextStatuses', []);
        $this->actingAs($this->customer)->getJson('/api/orders')->assertOk()->assertJsonCount(0, 'orders');
        $this->actingAs($this->customer)->postJson("/api/orders/{$orderId}/cancel")
            ->assertStatus(422)->assertJsonPath('code', 'RESERVATION_ORDER');
        $this->actingAs($this->owner)
            ->postJson("/api/businesses/mine/{$this->salon->id}/orders/{$orderId}/transition", ['to' => OrderStatus::CANCELLED])
            ->assertStatus(422)->assertJsonPath('code', 'RESERVATION_ORDER');

        // Not confirmable until the payment arrived.
        $this->businessMove($id, S::CONFIRMED)->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_PENDING')
            ->assertJsonPath('paymentStatus', OrderStatus::AWAITING_PAYMENT);

        $this->pay($orderId);
        $this->businessMove($id, S::CONFIRMED)->assertOk()
            ->assertJsonPath('reservation.payment.status', OrderStatus::PAID);

        // Done: the business keeps the payment.
        $this->travelTo($this->at('11:00'));
        $this->businessMove($id, S::COMPLETED)->assertOk()
            ->assertJsonPath('reservation.payment.status', OrderStatus::COMPLETED)
            ->assertJsonPath('reservation.payment.refundRequested', false);
    }

    public function test_cancelling_or_declining_a_paid_reservation_settles_its_payment(): void
    {
        config(['orders.reservations.payment' => 'full']);
        $times = ['10:00', '11:00', '12:00', '13:00', '14:00', '15:00'];
        $paidBooking = function (string $time, bool $pay = true): array {
            $response = $this->book($this->customer, $this->haircut, $this->at($time))->assertCreated();
            $orderId = $response->json('reservation.payment.orderId');
            if ($pay) {
                $this->pay($orderId);
            }

            return [$response->json('reservation.id'), $orderId];
        };
        $payment = fn (int $orderId) => Order::query()->findOrFail($orderId);

        // Declined after payment: always refunded.
        [$id, $orderId] = $paidBooking($times[0]);
        $this->businessMove($id, S::DECLINED, ['refund' => false])->assertOk();
        $this->assertSame([OrderStatus::CANCELLED, true], [$payment($orderId)->status, $payment($orderId)->needsRefund()]);

        // Cancelled by the customer before the business answered: refunded.
        [$id, $orderId] = $paidBooking($times[1]);
        $this->actingAs($this->customer)->postJson("/api/reservations/{$id}/cancel")->assertOk()
            ->assertJsonPath('reservation.payment.refundRequested', true);
        $this->assertSame(OrderStatus::CANCELLED, $payment($orderId)->status);

        // Cancelled by the customer after confirmation: the refund is the business's decision.
        [$id, $orderId] = $paidBooking($times[2]);
        $this->businessMove($id, S::CONFIRMED)->assertOk();
        $this->actingAs($this->customer)->postJson("/api/reservations/{$id}/cancel")->assertOk();
        $this->assertSame([OrderStatus::CANCELLED, false], [$payment($orderId)->status, $payment($orderId)->needsRefund()]);

        // Cancelled by the business: always refunded.
        [$id, $orderId] = $paidBooking($times[3]);
        $this->businessMove($id, S::CONFIRMED)->assertOk();
        $this->businessMove($id, S::CANCELLED)->assertOk();
        $this->assertTrue($payment($orderId)->needsRefund());

        // A business cannot cancel a paid booking and keep the money (3-14,
        // the order rule): refused, nothing changes.
        [$id, $orderId] = $paidBooking($times[4]);
        $this->businessMove($id, S::CONFIRMED)->assertOk();
        $this->businessMove($id, S::CANCELLED, ['refund' => false])
            ->assertStatus(422)->assertJsonPath('code', 'REFUND_REQUIRED')->assertJsonPath('status', S::CONFIRMED);
        $this->assertSame([OrderStatus::PAID, false], [$payment($orderId)->status, $payment($orderId)->needsRefund()]);
        $this->assertSame(S::CONFIRMED, \App\Models\Reservation::query()->findOrFail($id)->status);
        $this->businessMove($id, S::CANCELLED, ['refund' => true])->assertOk();
        $this->assertSame([OrderStatus::CANCELLED, true], [$payment($orderId)->status, $payment($orderId)->needsRefund()]);

        // Cancelled before paying: the payment is cancelled, nothing to refund.
        [$id, $orderId] = $paidBooking($times[5], pay: false);
        $this->actingAs($this->customer)->postJson("/api/reservations/{$id}/cancel")->assertOk();
        $this->assertSame([OrderStatus::CANCELLED, false], [$payment($orderId)->status, $payment($orderId)->needsRefund()]);

        // A priced service is paid; a free one never has a payment.
        $free = $this->service($this->salon, ['name' => 'Consultation', 'price_minor' => 0]);
        $this->book($this->customer, $free, $this->at('10:00'))->assertCreated()
            ->assertJsonPath('reservation.paymentMode', 'none')
            ->assertJsonPath('reservation.payment', null);
    }

    // ---- Expiry ----------------------------------------------------------

    public function test_an_unpaid_reservation_expires_and_frees_its_slot_and_a_second_run_changes_nothing(): void
    {
        config(['orders.reservations.payment' => 'full', 'orders.payment_window_minutes' => 15]);
        $bob = User::factory()->create();

        $unpaid = $this->book($this->customer, $this->haircut, $this->at('10:00'))->assertCreated();
        $paid = $this->book($this->customer, $this->haircut, $this->at('12:00'))->assertCreated();
        $this->pay($paid->json('reservation.payment.orderId'));

        // The slot is held while the payment window is open.
        $this->book($bob, $this->haircut, $this->at('10:00'))->assertStatus(409)->assertJsonPath('code', 'SLOT_FULL');
        $this->artisan('gocha:orders-expire')->expectsOutput('orders_expired=0')->assertSuccessful();

        $this->travel(16)->minutes();
        $this->artisan('gocha:orders-expire')->expectsOutput('orders_expired=1')->assertSuccessful();

        $reservation = Reservation::query()->findOrFail($unpaid->json('reservation.id'));
        $this->assertSame(S::CANCELLED, $reservation->status);
        $this->assertSame(OrderStatus::EXPIRED, $reservation->order->status);
        $this->assertSame(S::REQUESTED, Reservation::query()->findOrFail($paid->json('reservation.id'))->status);

        $trail = CommerceTransition::query()
            ->where('subject_type', CommerceTransition::RESERVATION)
            ->where('subject_id', $reservation->id)
            ->orderByDesc('id')
            ->first();
        $this->assertSame([A::SYSTEM, 'payment_expired'], [$trail->actor, $trail->reason]);

        // Again: nothing more.
        $transitions = CommerceTransition::query()->count();
        $this->artisan('gocha:orders-expire')
            ->expectsOutput('orders_expired=0')
            ->expectsOutput('reservations_closed=0')
            ->assertSuccessful();
        $this->assertSame($transitions, CommerceTransition::query()->count());

        // The slot is free for the next customer.
        $this->book($bob, $this->haircut, $this->at('10:00'))->assertCreated();
    }

    public function test_a_request_nobody_answered_is_closed_at_its_start_time(): void
    {
        config(['orders.reservations.payment' => 'full']);
        $massage = $this->service($this->salon, ['name' => 'Massage']);

        $ignored = $this->book($this->customer, $this->haircut, $this->at('10:00'))->assertCreated();
        $this->pay($ignored->json('reservation.payment.orderId'));
        $confirmed = $this->book($this->customer, $massage, $this->at('10:00'))->assertCreated();
        $this->pay($confirmed->json('reservation.payment.orderId'));
        $this->businessMove($confirmed->json('reservation.id'), S::CONFIRMED)->assertOk();

        $this->artisan('gocha:orders-expire')->expectsOutput('reservations_closed=0')->assertSuccessful();

        $this->travelTo($this->at('10:00'));
        $this->artisan('gocha:orders-expire')->expectsOutput('reservations_closed=1')->assertSuccessful();
        $this->artisan('gocha:orders-expire')->expectsOutput('reservations_closed=0')->assertSuccessful();

        $closed = Reservation::query()->findOrFail($ignored->json('reservation.id'));
        $this->assertSame(S::CANCELLED, $closed->status);
        // It was paid and never answered: the money goes back.
        $this->assertSame(OrderStatus::CANCELLED, $closed->order->status);
        $this->assertTrue($closed->order->needsRefund());
        $this->assertSame(S::CONFIRMED, Reservation::query()->findOrFail($confirmed->json('reservation.id'))->status);
    }

    // ---- Idempotent creation and limits ---------------------------------

    public function test_requesting_with_the_same_key_returns_the_same_reservation(): void
    {
        config(['orders.reservations.payment' => 'full']);
        $body = ['idempotencyKey' => 'booking-0001'];

        $id = $this->book($this->customer, $this->haircut, $this->at('10:00'), $body)->assertCreated()->json('reservation.id');
        // The retry is the same booking, not a clash with itself.
        $this->book($this->customer, $this->haircut, $this->at('10:00'), $body)
            ->assertOk()->assertJsonPath('reservation.id', $id);

        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(1, Order::query()->count());

        $this->book($this->customer, $this->haircut, $this->at('15:00'), $body)
            ->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(1, Reservation::query()->count());

        config(['orders.max_pending_reservations_per_customer' => 2]);
        $this->book($this->customer, $this->haircut, $this->at('12:00'))->assertCreated();
        $this->book($this->customer, $this->haircut, $this->at('14:00'))
            ->assertStatus(409)->assertJsonPath('code', 'TOO_MANY_OPEN_RESERVATIONS');
    }
}
