<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use App\Support\OrderKind;
use App\Support\OrderStatus;
use App\Support\ReservationStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

/**
 * The `group` list filter of the order screens (3-12): several statuses at
 * once on the 3-10 list routes, owner only on the business side, never
 * across businesses, and a business never sees a draft.
 */
class OrderListFilterTest extends TestCase
{
    use CommerceFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $customer;

    private BusinessListing $shop;

    private CatalogItem $haircut;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->customer = User::factory()->create();
        $this->shop = $this->listing($this->owner);
        $this->haircut = $this->service($this->shop);
    }

    private function orderIn(BusinessListing $shop, string $status, ?User $customer = null): Order
    {
        $order = Order::query()->create([
            'kind' => OrderKind::ORDER,
            'business_listing_id' => $shop->id,
            'business_name' => $shop->name,
            'customer_user_id' => ($customer ?? $this->customer)->id,
            'status' => $status,
            'fulfilment_type' => 'pickup',
            'currency' => 'USD',
            'total_minor' => 1250,
            'expires_at' => now()->addMinutes(15),
        ]);
        $order->lines()->create([
            'item_type' => 'product',
            'name' => 'Margherita',
            'unit_price_minor' => 1250,
            'options' => [],
            'quantity' => 1,
            'line_total_minor' => 1250,
        ]);

        return $order;
    }

    private function reservationIn(BusinessListing $shop, string $status, ?User $customer = null): Reservation
    {
        return Reservation::query()->create([
            'business_listing_id' => $shop->id,
            'business_name' => $shop->name,
            'customer_user_id' => ($customer ?? $this->customer)->id,
            'catalog_item_id' => null,
            'service_name' => 'Haircut',
            'duration_minutes' => 60,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
            'status' => $status,
            'currency' => 'USD',
            'idempotency_key' => 'key-'.Str::random(12),
            'request_hash' => str_repeat('0', 64),
        ]);
    }

    /** @return list<int> */
    private function ids(string $url, User $as, string $key): array
    {
        return array_map('intval', $this->actingAs($as)->getJson($url)->assertOk()->json("{$key}.*.id"));
    }

    public function test_every_status_is_in_exactly_one_group(): void
    {
        foreach ([[OrderStatus::listGroups(), OrderStatus::all()], [ReservationStatus::listGroups(), ReservationStatus::all()]] as [$groups, $all]) {
            $flat = array_merge(...array_values($groups));
            sort($flat);
            sort($all);
            $this->assertSame($all, $flat);
        }
    }

    public function test_the_owner_lists_orders_by_group_and_never_sees_drafts_or_another_business(): void
    {
        $byStatus = [];
        foreach (OrderStatus::all() as $status) {
            $byStatus[$status] = $this->orderIn($this->shop, $status)->id;
        }
        $otherOwner = User::factory()->create();
        $otherShop = $this->listing($otherOwner);
        $foreign = $this->orderIn($otherShop, OrderStatus::PAID, User::factory()->create())->id;

        $base = "/api/businesses/mine/{$this->shop->id}/orders";
        foreach (OrderStatus::listGroups() as $group => $statuses) {
            $expected = array_values(array_map(
                fn (string $s) => $byStatus[$s],
                array_filter($statuses, fn (string $s) => $s !== OrderStatus::DRAFT),
            ));
            rsort($expected);
            $this->assertSame($expected, $this->ids("{$base}?group={$group}", $this->owner, 'orders'), $group);
        }
        $this->assertNotContains($foreign, $this->ids("{$base}?group=active", $this->owner, 'orders'));

        // The customer's own list: drafts included, grouped the same way.
        $this->assertSame(
            [$byStatus[OrderStatus::AWAITING_PAYMENT], $byStatus[OrderStatus::DRAFT]],
            $this->ids('/api/orders?group=awaiting_payment', $this->customer, 'orders'),
        );

        // Owner only, and nothing of this business through another one.
        $stranger = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        foreach ([$stranger, $this->customer, $otherOwner, $admin] as $user) {
            $this->actingAs($user)->getJson("{$base}?group=active")->assertForbidden();
        }
        $this->assertSame(
            [$foreign],
            $this->ids("/api/businesses/mine/{$otherShop->id}/orders?group=active", $otherOwner, 'orders'),
        );
        $this->assertSame([], $this->ids('/api/orders?group=active', $stranger, 'orders'));

        $this->actingAs($this->owner)->getJson("{$base}?group=open")->assertStatus(422);
    }

    public function test_a_group_pages_with_before(): void
    {
        $ids = [];
        foreach ([OrderStatus::PAID, OrderStatus::RECEIVED, OrderStatus::COMPLETED, OrderStatus::READY] as $status) {
            $ids[$status] = $this->orderIn($this->shop, $status)->id;
        }
        $base = "/api/businesses/mine/{$this->shop->id}/orders?group=active&limit=2";

        $first = $this->actingAs($this->owner)->getJson($base)->assertOk();
        $this->assertSame([$ids[OrderStatus::READY], $ids[OrderStatus::RECEIVED]], array_map('intval', $first->json('orders.*.id')));
        $next = $first->json('paging.nextBefore');
        $this->assertSame($ids[OrderStatus::RECEIVED], $next);

        $second = $this->actingAs($this->owner)->getJson("{$base}&before={$next}")->assertOk();
        $this->assertSame([$ids[OrderStatus::PAID]], array_map('intval', $second->json('orders.*.id')));
        $this->assertNull($second->json('paging.nextBefore'));
    }

    public function test_the_owner_lists_reservations_by_group_and_never_another_business(): void
    {
        $byStatus = [];
        foreach (ReservationStatus::all() as $status) {
            $byStatus[$status] = $this->reservationIn($this->shop, $status)->id;
        }
        $otherOwner = User::factory()->create();
        $otherShop = $this->listing($otherOwner);
        $foreign = $this->reservationIn($otherShop, ReservationStatus::REQUESTED, User::factory()->create())->id;

        $base = "/api/businesses/mine/{$this->shop->id}/reservations";
        foreach (ReservationStatus::listGroups() as $group => $statuses) {
            $expected = array_map(fn (string $s) => $byStatus[$s], $statuses);
            rsort($expected);
            $this->assertSame($expected, $this->ids("{$base}?group={$group}", $this->owner, 'reservations'), $group);
            $this->assertSame($expected, $this->ids("/api/reservations?group={$group}", $this->customer, 'reservations'), $group);
        }

        foreach ([User::factory()->create(), $this->customer, $otherOwner] as $user) {
            $this->actingAs($user)->getJson("{$base}?group=active")->assertForbidden();
        }
        $this->assertSame(
            [$foreign],
            $this->ids("/api/businesses/mine/{$otherShop->id}/reservations?group=active", $otherOwner, 'reservations'),
        );
        $this->actingAs($this->owner)->getJson("{$base}?group=awaiting_payment")->assertStatus(422);
    }
}
