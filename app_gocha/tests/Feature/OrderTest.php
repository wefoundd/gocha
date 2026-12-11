<?php

namespace Tests\Feature;

use App\Exceptions\OrderException;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\CommerceTransition;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Auth\AccountDeletionService;
use App\Services\Business\BusinessChatService;
use App\Services\Business\CatalogService;
use App\Services\Commerce\CommerceService;
use App\Support\BusinessListingStatus;
use App\Support\OrderActor as A;
use App\Support\OrderKind;
use App\Support\OrderStatus as S;
use App\Support\OrderTransitions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

/**
 * Orders (3-10, docs/design/orders.md): the state machine, who may do what,
 * stock under the lock, expiry, idempotent creation and money snapshots.
 */
class OrderTest extends TestCase
{
    use CommerceFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $customer;

    private BusinessListing $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['orders.create_per_minute' => 1000, 'orders.max_open_unpaid_per_customer' => 1000]);

        $this->owner = User::factory()->create();
        $this->customer = User::factory()->create();
        $this->shop = $this->listing($this->owner);
    }

    private function commerce(): CommerceService
    {
        return app(CommerceService::class);
    }

    /** An order put straight into a status, for the transition tables. */
    private function orderIn(string $status, string $fulfilment = 'pickup', ?CatalogItem $item = null, int $quantity = 1): Order
    {
        $unpaid = in_array($status, [S::DRAFT, S::AWAITING_PAYMENT, S::CANCELLED, S::EXPIRED], true);
        $order = Order::query()->create([
            'kind' => OrderKind::ORDER,
            'business_listing_id' => $this->shop->id,
            'business_name' => $this->shop->name,
            'customer_user_id' => $this->customer->id,
            'status' => $status,
            'fulfilment_type' => $fulfilment,
            'delivery_address' => $fulfilment === 'delivery' ? '1 Main St' : null,
            'currency' => 'USD',
            'total_minor' => 1250 * $quantity,
            'expires_at' => now()->addMinutes(15),
            'paid_at' => $unpaid ? null : now(),
        ]);
        $order->lines()->create([
            'catalog_item_id' => $item?->id,
            'item_type' => 'product',
            'name' => 'Margherita',
            'unit_price_minor' => 1250,
            'options' => [],
            'quantity' => $quantity,
            'line_total_minor' => 1250 * $quantity,
            'stock_decremented' => $item !== null,
        ]);

        return $order;
    }

    private function businessMove(Order $order, string $to, array $extra = [])
    {
        return $this->actingAs($this->owner)->postJson(
            "/api/businesses/mine/{$this->shop->id}/orders/{$order->id}/transition",
            array_merge(['to' => $to], $extra),
        );
    }

    // ---- The transition table -------------------------------------------

    public function test_the_transition_table_is_exactly_this(): void
    {
        $order = [
            [S::DRAFT, S::AWAITING_PAYMENT, A::CUSTOMER],
            [S::DRAFT, S::CANCELLED, A::CUSTOMER],
            [S::DRAFT, S::CANCELLED, A::SYSTEM],
            [S::DRAFT, S::EXPIRED, A::SYSTEM],
            [S::AWAITING_PAYMENT, S::PAID, A::SYSTEM],
            [S::AWAITING_PAYMENT, S::CANCELLED, A::CUSTOMER],
            [S::AWAITING_PAYMENT, S::CANCELLED, A::BUSINESS],
            [S::AWAITING_PAYMENT, S::CANCELLED, A::SYSTEM],
            [S::AWAITING_PAYMENT, S::EXPIRED, A::SYSTEM],
            [S::PAID, S::RECEIVED, A::BUSINESS],
            [S::PAID, S::CANCELLED, A::BUSINESS],
            [S::PAID, S::CANCELLED, A::SYSTEM],
            [S::PAID, S::REFUNDED, A::SYSTEM],
            [S::RECEIVED, S::PREPARING, A::BUSINESS],
            [S::RECEIVED, S::CANCELLED, A::BUSINESS],
            [S::RECEIVED, S::CANCELLED, A::SYSTEM],
            [S::RECEIVED, S::REFUNDED, A::SYSTEM],
            [S::PREPARING, S::OUT_FOR_DELIVERY, A::BUSINESS],
            [S::PREPARING, S::READY, A::BUSINESS],
            [S::PREPARING, S::CANCELLED, A::BUSINESS],
            [S::PREPARING, S::CANCELLED, A::SYSTEM],
            [S::PREPARING, S::REFUNDED, A::SYSTEM],
            [S::OUT_FOR_DELIVERY, S::DELIVERED, A::BUSINESS],
            [S::OUT_FOR_DELIVERY, S::CANCELLED, A::BUSINESS],
            [S::OUT_FOR_DELIVERY, S::CANCELLED, A::SYSTEM],
            [S::OUT_FOR_DELIVERY, S::REFUNDED, A::SYSTEM],
            [S::READY, S::COMPLETED, A::BUSINESS],
            [S::READY, S::CANCELLED, A::BUSINESS],
            [S::READY, S::CANCELLED, A::SYSTEM],
            [S::READY, S::REFUNDED, A::SYSTEM],
            [S::DELIVERED, S::REFUNDED, A::SYSTEM],
            [S::COMPLETED, S::REFUNDED, A::SYSTEM],
            [S::CANCELLED, S::REFUNDED, A::SYSTEM],
            [S::EXPIRED, S::REFUNDED, A::SYSTEM],
        ];
        $reservation = [
            [S::AWAITING_PAYMENT, S::PAID, A::SYSTEM],
            [S::AWAITING_PAYMENT, S::CANCELLED, A::CUSTOMER],
            [S::AWAITING_PAYMENT, S::CANCELLED, A::BUSINESS],
            [S::AWAITING_PAYMENT, S::CANCELLED, A::SYSTEM],
            [S::AWAITING_PAYMENT, S::EXPIRED, A::SYSTEM],
            [S::PAID, S::COMPLETED, A::BUSINESS],
            [S::PAID, S::CANCELLED, A::CUSTOMER],
            [S::PAID, S::CANCELLED, A::BUSINESS],
            [S::PAID, S::CANCELLED, A::SYSTEM],
            [S::PAID, S::REFUNDED, A::SYSTEM],
            [S::COMPLETED, S::REFUNDED, A::SYSTEM],
            [S::CANCELLED, S::REFUNDED, A::SYSTEM],
            [S::EXPIRED, S::REFUNDED, A::SYSTEM],
        ];

        foreach ([OrderKind::ORDER => $order, OrderKind::RESERVATION => $reservation] as $kind => $allowed) {
            foreach (S::all() as $from) {
                foreach (S::all() as $to) {
                    foreach ([A::CUSTOMER, A::BUSINESS, A::SYSTEM] as $actor) {
                        $this->assertSame(
                            in_array([$from, $to, $actor], $allowed, true),
                            OrderTransitions::allows($kind, $from, $to, $actor),
                            "{$kind}: {$from} -> {$to} by {$actor}",
                        );
                    }
                }
            }
        }

        // No client can ask for a system move, whatever the state.
        foreach ([S::PAID, S::EXPIRED, S::REFUNDED] as $systemOnly) {
            $this->assertNotContains($systemOnly, OrderTransitions::businessTargets());
        }
    }

    public function test_business_moves_allowed_and_refused_from_every_status(): void
    {
        // More than the 60 requests a minute the API allows one user.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        $paths = [
            'delivery' => [
                S::AWAITING_PAYMENT => [S::CANCELLED],
                S::PAID => [S::RECEIVED, S::CANCELLED],
                S::RECEIVED => [S::PREPARING, S::CANCELLED],
                S::PREPARING => [S::OUT_FOR_DELIVERY, S::CANCELLED],
                S::OUT_FOR_DELIVERY => [S::DELIVERED, S::CANCELLED],
                S::DELIVERED => [],
                S::CANCELLED => [],
                S::EXPIRED => [],
                S::REFUNDED => [],
            ],
            'pickup' => [
                S::AWAITING_PAYMENT => [S::CANCELLED],
                S::PAID => [S::RECEIVED, S::CANCELLED],
                S::RECEIVED => [S::PREPARING, S::CANCELLED],
                S::PREPARING => [S::READY, S::CANCELLED],
                S::READY => [S::COMPLETED, S::CANCELLED],
                S::COMPLETED => [],
                S::CANCELLED => [],
                S::EXPIRED => [],
                S::REFUNDED => [],
            ],
        ];
        $otherBranch = ['delivery' => S::READY, 'pickup' => S::OUT_FOR_DELIVERY];

        foreach ($paths as $fulfilment => $table) {
            foreach ($table as $from => $allowed) {
                foreach (OrderTransitions::businessTargets() as $to) {
                    $order = $this->orderIn($from, $fulfilment);
                    $response = $this->businessMove($order, $to);
                    $label = "{$fulfilment}: {$from} -> {$to}";

                    if (in_array($to, $allowed, true)) {
                        $response->assertOk()->assertJsonPath('order.status', $to);
                        $this->assertSame($to, $order->fresh()->status, $label);

                        continue;
                    }

                    if ($to === $from) {
                        $response->assertStatus(409)->assertJsonPath('code', 'ALREADY_IN_STATUS');
                    } elseif ($from === S::PREPARING && $to === $otherBranch[$fulfilment]) {
                        $response->assertStatus(422)->assertJsonPath('code', 'WRONG_FULFILMENT');
                    } else {
                        $response->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
                    }
                    $response->assertJsonPath('status', $from);
                    $this->assertSame($from, $order->fresh()->status, $label);
                    $this->assertSame(0, CommerceTransition::query()->where('subject_id', $order->id)->count(), $label);
                }
            }
        }
    }

    public function test_a_business_cannot_ask_for_a_system_status(): void
    {
        $order = $this->orderIn(S::AWAITING_PAYMENT);

        foreach ([S::PAID, S::REFUNDED, S::EXPIRED, S::DRAFT, S::AWAITING_PAYMENT, 'nonsense'] as $to) {
            $this->businessMove($order, $to)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');
        }
        $this->assertSame(S::AWAITING_PAYMENT, $order->fresh()->status);

        // And no route marks an order paid.
        foreach (['pay', 'paid', 'mark-paid', 'refund', 'expire'] as $path) {
            $this->actingAs($this->customer)->postJson("/api/orders/{$order->id}/{$path}")->assertNotFound();
            $this->actingAs($this->owner)
                ->postJson("/api/businesses/mine/{$this->shop->id}/orders/{$order->id}/{$path}")
                ->assertNotFound();
        }
        $this->assertNull($order->fresh()->paid_at);
    }

    public function test_customer_moves_allowed_and_refused_from_every_status(): void
    {
        foreach (S::all() as $from) {
            $order = $this->orderIn($from);
            $cancel = $this->actingAs($this->customer)->postJson("/api/orders/{$order->id}/cancel");
            if (in_array($from, [S::DRAFT, S::AWAITING_PAYMENT], true)) {
                $cancel->assertOk()->assertJsonPath('order.status', S::CANCELLED);
            } else {
                $cancel->assertStatus(409)
                    ->assertJsonPath('code', $from === S::CANCELLED ? 'ALREADY_IN_STATUS' : 'INVALID_TRANSITION')
                    ->assertJsonPath('status', $from);
                $this->assertSame($from, $order->fresh()->status, "cancel from {$from}");
            }

            $order = $this->orderIn($from);
            $submit = $this->actingAs($this->customer)->postJson("/api/orders/{$order->id}/submit");
            if ($from === S::DRAFT) {
                $submit->assertOk()->assertJsonPath('order.status', S::AWAITING_PAYMENT);
            } else {
                $submit->assertStatus(409)
                    ->assertJsonPath('code', $from === S::AWAITING_PAYMENT ? 'ALREADY_IN_STATUS' : 'INVALID_TRANSITION');
                $this->assertSame($from, $order->fresh()->status, "submit from {$from}");
            }
        }
    }

    public function test_system_moves_allowed_and_refused_from_every_status(): void
    {
        $paidStates = [
            S::PAID, S::RECEIVED, S::PREPARING, S::OUT_FOR_DELIVERY, S::READY, S::DELIVERED, S::COMPLETED,
        ];

        foreach (S::all() as $from) {
            // Payment succeeded.
            $order = $this->orderIn($from);
            if ($from === S::DRAFT) {
                $this->assertRefused('INVALID_TRANSITION', fn () => $this->pay($order->id));
                $this->assertNull($order->fresh()->paid_at);
            } else {
                $paid = $this->pay($order->id);
                $this->assertSame($from === S::AWAITING_PAYMENT ? S::PAID : $from, $paid->status, "pay from {$from}");
                $this->assertNotNull($paid->paid_at);
                // Paid after it was closed: the money is owed back.
                $this->assertSame(in_array($from, [S::CANCELLED, S::EXPIRED], true), $paid->needsRefund(), "pay from {$from}");
            }

            // Refund completed.
            $order = $this->orderIn($from);
            if (in_array($from, $paidStates, true) || $from === S::REFUNDED) {
                $this->assertSame(S::REFUNDED, $this->commerce()->markOrderRefunded($order->id)->status);
            } else {
                // Never paid: there is nothing to refund.
                $this->assertRefused('INVALID_TRANSITION', fn () => $this->commerce()->markOrderRefunded($order->id));
                $this->assertSame($from, $order->fresh()->status, "refund from {$from}");
            }

            // Payment window passed.
            $order = $this->orderIn($from);
            $order->forceFill(['expires_at' => now()->subMinute()])->save();
            $expired = $this->commerce()->expireOrder($order->id);
            $unpaid = in_array($from, [S::DRAFT, S::AWAITING_PAYMENT], true);
            $this->assertSame($unpaid, $expired, "expire from {$from}");
            $this->assertSame($unpaid ? S::EXPIRED : $from, $order->fresh()->status, "expire from {$from}");
        }
    }

    private function assertRefused(string $code, callable $call): void
    {
        try {
            $call();
        } catch (OrderException $e) {
            $this->assertSame($code, $e->errorCode);

            return;
        }
        $this->fail("Expected {$code}.");
    }

    // ---- Who may do what -------------------------------------------------

    public function test_who_may_order_from_a_business(): void
    {
        $item = $this->product($this->shop);
        $lines = [['itemId' => $item->id, 'quantity' => 1]];

        $this->postJson("/api/businesses/{$this->shop->id}/orders", [])->assertUnauthorized();

        // Not from your own business.
        $this->placeOrder($this->owner, $this->shop, $lines)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        // Not from a business that is not approved: it does not exist for customers.
        foreach ([BusinessListingStatus::DRAFT, BusinessListingStatus::PENDING_REVIEW, BusinessListingStatus::UNPUBLISHED] as $status) {
            $hidden = $this->listing(User::factory()->create(), $status);
            $hiddenItem = $this->product($hidden);
            $this->placeOrder($this->customer, $hidden, [['itemId' => $hiddenItem->id, 'quantity' => 1]])
                ->assertNotFound();
        }

        // Not across a block, whoever made it.
        $blocker = User::factory()->create();
        UserBlock::query()->create(['blocker_user_id' => $blocker->id, 'blocked_user_id' => $this->owner->id]);
        $this->placeOrder($blocker, $this->shop, $lines)->assertForbidden();

        $blocked = User::factory()->create();
        UserBlock::query()->create(['blocker_user_id' => $this->owner->id, 'blocked_user_id' => $blocked->id]);
        $this->placeOrder($blocked, $this->shop, $lines)->assertForbidden();

        $this->assertSame(0, Order::query()->count());

        $this->placeOrder($this->customer, $this->shop, $lines)->assertCreated();
    }

    public function test_only_the_customer_and_the_owner_reach_an_order(): void
    {
        $item = $this->product($this->shop);
        $id = $this->placeOrder($this->customer, $this->shop, [['itemId' => $item->id, 'quantity' => 1]])
            ->assertCreated()->json('order.id');

        $stranger = User::factory()->create();
        $otherOwner = User::factory()->create();
        $otherShop = $this->listing($otherOwner);
        $admin = User::factory()->create(['is_admin' => true]);
        $businessBase = "/api/businesses/mine/{$this->shop->id}/orders";

        // Customer routes: the customer only, not even the owner.
        foreach ([$stranger, $this->owner, $admin] as $user) {
            $this->actingAs($user)->getJson("/api/orders/{$id}")->assertForbidden();
            $this->actingAs($user)->postJson("/api/orders/{$id}/cancel")->assertForbidden();
            $this->actingAs($user)->postJson("/api/orders/{$id}/submit")->assertForbidden();
            $this->actingAs($user)->getJson('/api/orders')->assertOk()->assertJsonCount(0, 'orders');
        }

        // Business routes: the owner only.
        foreach ([$stranger, $this->customer, $otherOwner, $admin] as $user) {
            $this->actingAs($user)->getJson($businessBase)->assertForbidden();
            $this->actingAs($user)->getJson("{$businessBase}/{$id}")->assertForbidden();
            $this->actingAs($user)->postJson("{$businessBase}/{$id}/transition", ['to' => S::CANCELLED])->assertForbidden();
        }

        // Another owner cannot reach it through their own business either.
        $this->actingAs($otherOwner)->getJson("/api/businesses/mine/{$otherShop->id}/orders/{$id}")->assertNotFound();
        $this->actingAs($otherOwner)
            ->postJson("/api/businesses/mine/{$otherShop->id}/orders/{$id}/transition", ['to' => S::CANCELLED])
            ->assertNotFound();
        $this->actingAs($otherOwner)->getJson("/api/businesses/mine/{$otherShop->id}/orders")
            ->assertOk()->assertJsonCount(0, 'orders');

        $this->assertSame(S::AWAITING_PAYMENT, Order::query()->findOrFail($id)->status);

        $this->actingAs($this->customer)->getJson("/api/orders/{$id}")->assertOk()
            ->assertJsonPath('order.canCancel', true)
            ->assertJsonMissingPath('order.feeBps');
        $this->actingAs($this->customer)->getJson('/api/orders')->assertOk()->assertJsonPath('orders.0.id', $id);
        $this->actingAs($this->owner)->getJson("{$businessBase}/{$id}")->assertOk()
            ->assertJsonPath('order.nextStatuses', [S::CANCELLED])
            ->assertJsonPath('order.feeBps', null)
            ->assertJsonPath('order.feeMinor', null);
        $this->actingAs($this->owner)->getJson($businessBase)->assertOk()->assertJsonPath('orders.0.id', $id);

        // The service refuses the wrong person even without the controller.
        $order = Order::query()->findOrFail($id);
        $this->assertRefused('FORBIDDEN', fn () => $this->commerce()->cancelOrderAsCustomer($order, $stranger));
        $this->assertRefused('FORBIDDEN', fn () => $this->commerce()->transitionOrderAsBusiness($order, $otherOwner, S::CANCELLED));
    }

    public function test_a_draft_is_private_to_the_customer_and_holds_stock(): void
    {
        $item = $this->product($this->shop, ['stock' => 2]);
        $id = $this->placeOrder($this->customer, $this->shop, [['itemId' => $item->id, 'quantity' => 2]], ['draft' => true])
            ->assertCreated()
            ->assertJsonPath('order.status', S::DRAFT)
            ->assertJsonPath('order.canSubmit', true)
            ->json('order.id');
        $this->assertSame(0, $this->stock($item));

        $base = "/api/businesses/mine/{$this->shop->id}/orders";
        $this->actingAs($this->owner)->getJson($base)->assertOk()->assertJsonCount(0, 'orders');
        $this->actingAs($this->owner)->getJson("{$base}/{$id}")->assertNotFound();
        $this->actingAs($this->owner)->postJson("{$base}/{$id}/transition", ['to' => S::CANCELLED])->assertNotFound();

        $this->travel(10)->minutes();
        $this->actingAs($this->customer)->postJson("/api/orders/{$id}/submit")->assertOk()
            ->assertJsonPath('order.status', S::AWAITING_PAYMENT);
        // The payment window starts again at submit.
        $this->travel(10)->minutes();
        $this->assertSame(0, $this->commerce()->expireDueOrders());
        $this->actingAs($this->owner)->getJson("{$base}/{$id}")->assertOk();
    }

    // ---- Creation: validation, options, snapshots -----------------------

    public function test_money_is_snapshotted_and_later_catalog_edits_do_not_change_it(): void
    {
        $pizza = $this->product($this->shop, ['name' => 'Margherita', 'price_minor' => 1250, 'stock' => 10]);
        $size = $this->optionGroup($pizza, 'Size', true, 'single', ['Small' => 0, 'Large' => 300]);
        $extra = $this->optionGroup($pizza, 'Extras', false, 'multi', ['Olives' => 150, 'Basil' => 50]);
        $cola = $this->product($this->shop, ['name' => 'Cola', 'price_minor' => 299]);

        $response = $this->placeOrder($this->customer, $this->shop, [
            ['itemId' => $pizza->id, 'quantity' => 2, 'options' => [$size['Large'], $extra['Olives'], $extra['Basil']]],
            ['itemId' => $pizza->id, 'quantity' => 1, 'options' => [$size['Small']]],
            ['itemId' => $cola->id, 'quantity' => 3],
        ], ['fulfilment' => 'delivery', 'address' => '1 Main St', 'note' => 'Ring twice'])
            ->assertCreated()
            ->assertJsonPath('order.status', S::AWAITING_PAYMENT)
            ->assertJsonPath('order.currency', 'USD')
            ->assertJsonPath('order.currencyDecimals', 2)
            ->assertJsonPath('order.fulfilment.type', 'delivery')
            ->assertJsonPath('order.fulfilment.address', '1 Main St')
            ->assertJsonPath('order.note', 'Ring twice')
            // (1250 + 300 + 150 + 50) * 2 + 1250 + 299 * 3
            ->assertJsonPath('order.totalMinor', 3500 + 1250 + 897)
            ->assertJsonPath('order.lines.0.unitPriceMinor', 1250)
            ->assertJsonPath('order.lines.0.optionsTotalMinor', 500)
            ->assertJsonPath('order.lines.0.lineTotalMinor', 3500)
            ->assertJsonPath('order.lines.0.options.0.group', 'Size')
            ->assertJsonPath('order.lines.0.options.0.value', 'Large')
            ->assertJsonPath('order.lines.0.options.0.priceDeltaMinor', 300)
            ->assertJsonPath('order.lines.2.lineTotalMinor', 897);
        $id = $response->json('order.id');
        $before = $response->json('order.lines');
        $this->assertSame(7, $this->stock($pizza));

        $order = Order::query()->findOrFail($id);
        $this->assertNull($order->fee_bps);
        $this->assertNull($order->fee_minor);
        $this->assertNull($order->payment_intent_id);

        // The owner reprices, renames, drops options and deletes an item.
        $catalog = app(CatalogService::class);
        $catalog->update($pizza->fresh(), [
            'name' => 'Pizza',
            'priceMinor' => 9999,
            'options' => [],
        ]);
        $catalog->delete($cola->fresh());

        $after = $this->actingAs($this->customer)->getJson("/api/orders/{$id}")
            ->assertOk()
            ->assertJsonPath('order.totalMinor', 5647)
            ->json('order.lines');
        $this->assertSame($before, $after);
    }

    public function test_bad_lines_are_refused_and_nothing_is_taken(): void
    {
        $pizza = $this->product($this->shop, ['stock' => 5]);
        $size = $this->optionGroup($pizza, 'Size', true, 'single', ['Small' => 0, 'Large' => 300]);
        $cola = $this->product($this->shop, ['name' => 'Cola', 'stock' => 5]);
        $colaIce = $this->optionGroup($cola, 'Ice', false, 'single', ['Ice' => 0]);
        $hidden = $this->product($this->shop, ['is_available' => false]);
        $deleted = $this->product($this->shop);
        $deleted->delete();
        $haircut = $this->service($this->shop);
        $elsewhere = $this->product($this->listing(User::factory()->create()));
        $good = ['itemId' => $cola->id, 'quantity' => 1];

        $cases = [
            // Option tampering.
            'required group missing' => [['itemId' => $pizza->id, 'quantity' => 1], 422, 'INVALID_OPTIONS'],
            'two of a single group' => [['itemId' => $pizza->id, 'quantity' => 1, 'options' => [$size['Small'], $size['Large']]], 422, 'INVALID_OPTIONS'],
            'value of another item' => [['itemId' => $pizza->id, 'quantity' => 1, 'options' => [$size['Small'], $colaIce['Ice']]], 422, 'INVALID_OPTIONS'],
            'same value twice' => [['itemId' => $pizza->id, 'quantity' => 1, 'options' => [$size['Small'], $size['Small']]], 422, 'INVALID_OPTIONS'],
            'unknown value' => [['itemId' => $pizza->id, 'quantity' => 1, 'options' => [$size['Small'], 999999]], 422, 'INVALID_OPTIONS'],
            // Items that cannot be sold.
            'hidden item' => [['itemId' => $hidden->id, 'quantity' => 1], 409, 'ITEM_UNAVAILABLE'],
            'deleted item' => [['itemId' => $deleted->id, 'quantity' => 1], 409, 'ITEM_UNAVAILABLE'],
            'missing item' => [['itemId' => 999999, 'quantity' => 1], 409, 'ITEM_UNAVAILABLE'],
            'item of another business' => [['itemId' => $elsewhere->id, 'quantity' => 1], 409, 'ITEM_UNAVAILABLE'],
            'a service' => [['itemId' => $haircut->id, 'quantity' => 1], 422, 'ITEM_NOT_ORDERABLE'],
            // Shapes.
            'zero quantity' => [['itemId' => $cola->id, 'quantity' => 0], 422, 'VALIDATION_ERROR'],
            'fraction quantity' => [['itemId' => $cola->id, 'quantity' => 1.5], 422, 'VALIDATION_ERROR'],
            'too many' => [['itemId' => $cola->id, 'quantity' => 100], 422, 'VALIDATION_ERROR'],
        ];

        foreach ($cases as $label => [$line, $status, $code]) {
            // A good line first: the whole order must be refused, not just the bad line.
            $response = $this->placeOrder($this->customer, $this->shop, [$good, $line]);
            $this->assertSame($status, $response->status(), $label);
            $this->assertSame($code, $response->json('code'), $label);
        }

        $this->placeOrder($this->customer, $this->shop, [$good], ['fulfilment' => 'delivery'])->assertStatus(422);
        $this->placeOrder($this->customer, $this->shop, [$good], ['fulfilment' => 'teleport'])->assertStatus(422);
        $this->placeOrder($this->customer, $this->shop, [$good], ['idempotencyKey' => null])->assertStatus(422);
        $this->placeOrder($this->customer, $this->shop, [])->assertStatus(422);

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(5, $this->stock($pizza));
        $this->assertSame(5, $this->stock($cola));
    }

    public function test_an_order_with_nothing_to_pay_does_not_wait_for_payment(): void
    {
        $sample = $this->product($this->shop, ['name' => 'Free sample', 'price_minor' => 0, 'stock' => 3]);

        $id = $this->placeOrder($this->customer, $this->shop, [['itemId' => $sample->id, 'quantity' => 1]])
            ->assertCreated()
            ->assertJsonPath('order.status', S::PAID)
            ->assertJsonPath('order.totalMinor', 0)
            ->json('order.id');

        $last = CommerceTransition::query()->where('subject_id', $id)->orderByDesc('id')->first();
        $this->assertSame([A::SYSTEM, 'nothing_to_pay'], [$last->actor, $last->reason]);
    }

    // ---- Stock: no overselling ------------------------------------------

    public function test_the_last_item_cannot_be_oversold(): void
    {
        $pizza = $this->product($this->shop, ['stock' => 1]);
        $bob = User::factory()->create();
        $line = [['itemId' => $pizza->id, 'quantity' => 1]];

        // Both buyers saw "in stock". The first takes it.
        $first = $this->placeOrder($this->customer, $this->shop, $line)->assertCreated()->json('order.id');
        $this->placeOrder($bob, $this->shop, $line)
            ->assertStatus(409)
            ->assertJsonPath('code', 'OUT_OF_STOCK')
            ->assertJsonPath('itemId', $pizza->id);

        $this->assertSame(0, $this->stock($pizza));
        $this->assertSame(1, Order::query()->count());

        // It comes back when the first order is cancelled, and the next buyer gets it.
        $this->actingAs($this->customer)->postJson("/api/orders/{$first}/cancel")->assertOk();
        $this->assertSame(1, $this->stock($pizza));
        $this->placeOrder($bob, $this->shop, $line)->assertCreated();
        $this->assertSame(0, $this->stock($pizza));
    }

    public function test_stock_is_counted_across_lines_and_a_refused_order_takes_nothing(): void
    {
        $pizza = $this->product($this->shop, ['stock' => 3]);
        $size = $this->optionGroup($pizza, 'Size', false, 'single', ['Small' => 0, 'Large' => 300]);
        $cola = $this->product($this->shop, ['name' => 'Cola', 'stock' => 10]);
        $water = $this->product($this->shop, ['name' => 'Water', 'stock' => null]);

        // Two lines of the same pizza, 2 + 2 > 3: refused, and the cola is not taken either.
        $this->placeOrder($this->customer, $this->shop, [
            ['itemId' => $cola->id, 'quantity' => 4],
            ['itemId' => $pizza->id, 'quantity' => 2, 'options' => [$size['Small']]],
            ['itemId' => $pizza->id, 'quantity' => 2, 'options' => [$size['Large']]],
        ])->assertStatus(409)->assertJsonPath('code', 'OUT_OF_STOCK')->assertJsonPath('itemId', $pizza->id);
        $this->assertSame(3, $this->stock($pizza));
        $this->assertSame(10, $this->stock($cola));

        // 2 + 1 fits. Unlimited stock never blocks and stays unlimited.
        $this->placeOrder($this->customer, $this->shop, [
            ['itemId' => $pizza->id, 'quantity' => 2, 'options' => [$size['Small']]],
            ['itemId' => $pizza->id, 'quantity' => 1, 'options' => [$size['Large']]],
            ['itemId' => $water->id, 'quantity' => 99],
        ])->assertCreated();
        $this->assertSame(0, $this->stock($pizza));
        $this->assertNull($this->stock($water));
    }

    public function test_cancelling_gives_stock_back_once_and_only_before_preparing(): void
    {
        $pizza = $this->product($this->shop, ['stock' => 10]);
        $water = $this->product($this->shop, ['name' => 'Water', 'stock' => null]);
        $order = fn () => $this->placeOrder($this->customer, $this->shop, [
            ['itemId' => $pizza->id, 'quantity' => 2],
            ['itemId' => $water->id, 'quantity' => 1],
        ])->assertCreated()->json('order.id');

        // Paid, then declined by the business: stock back, refund asked for.
        $id = $order();
        $this->assertSame(8, $this->stock($pizza));
        $this->pay($id);
        $this->businessMove(Order::query()->findOrFail($id), S::CANCELLED, ['reason' => 'Oven broke'])
            ->assertOk()
            ->assertJsonPath('order.status', S::CANCELLED)
            ->assertJsonPath('order.refundRequested', true);
        $this->assertSame(10, $this->stock($pizza));
        $this->assertNull($this->stock($water));

        // The refund arriving later does not give it back a second time.
        $this->assertSame(S::REFUNDED, $this->commerce()->markOrderRefunded($id)->status);
        $this->assertSame(S::REFUNDED, $this->commerce()->markOrderRefunded($id)->status);
        $this->assertSame(10, $this->stock($pizza));

        // Cancelled once the kitchen started: the owner recounts, nothing comes back.
        $id = $order();
        $this->pay($id);
        $made = Order::query()->findOrFail($id);
        $this->businessMove($made, S::RECEIVED)->assertOk();
        $this->businessMove($made, S::PREPARING)->assertOk();
        // Keeping the money is not an option once paid and before `ready` (REFUND_REQUIRED).
        $this->businessMove($made, S::CANCELLED, ['refund' => false])
            ->assertStatus(422)
            ->assertJsonPath('code', 'REFUND_REQUIRED')
            ->assertJsonPath('status', S::PREPARING);
        $this->businessMove($made, S::CANCELLED)
            ->assertOk()
            ->assertJsonPath('order.refundRequested', true);
        $this->assertSame(8, $this->stock($pizza));

        // An unpaid cancel never asks for a refund.
        $id = $order();
        $this->businessMove(Order::query()->findOrFail($id), S::CANCELLED)
            ->assertOk()
            ->assertJsonPath('order.refundRequested', false);
        $this->assertSame(8, $this->stock($pizza));

        // The owner made the item unlimited meanwhile: nothing to give back.
        $id = $order();
        $this->assertSame(6, $this->stock($pizza));
        $pizza->fresh()->forceFill(['stock' => null])->save();
        $this->actingAs($this->customer)->postJson("/api/orders/{$id}/cancel")->assertOk();
        $this->assertNull($this->stock($pizza));
    }

    public function test_a_business_keeps_the_payment_only_after_a_failed_handover(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        // Paid, and not handed over yet: a cancel must give the money back.
        foreach ([S::PAID, S::RECEIVED, S::PREPARING] as $from) {
            foreach (['delivery', 'pickup'] as $fulfilment) {
                $order = $this->orderIn($from, $fulfilment);
                $this->businessMove($order, S::CANCELLED, ['refund' => false])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'REFUND_REQUIRED')
                    ->assertJsonPath('status', $from);
                $this->assertSame($from, $order->fresh()->status);
                $this->assertNull($order->fresh()->refund_requested_at);
                $this->assertSame(0, CommerceTransition::query()->where('subject_id', $order->id)->count());

                $this->businessMove($order, S::CANCELLED)->assertOk()->assertJsonPath('order.refundRequested', true);
            }
        }

        // A pickup nobody collected, a delivery that failed at the door: the business may keep it.
        foreach ([[S::READY, 'pickup'], [S::OUT_FOR_DELIVERY, 'delivery']] as [$from, $fulfilment]) {
            $order = $this->orderIn($from, $fulfilment);
            $this->businessMove($order, S::CANCELLED, ['refund' => false])
                ->assertOk()
                ->assertJsonPath('order.status', S::CANCELLED)
                ->assertJsonPath('order.refundRequested', false);
            $this->assertFalse($order->fresh()->needsRefund());

            // The default is still to refund.
            $order = $this->orderIn($from, $fulfilment);
            $this->businessMove($order, S::CANCELLED)->assertOk()->assertJsonPath('order.refundRequested', true);
        }

        // Nothing was paid: there is nothing to keep or refund, so the flag does not matter.
        $order = $this->orderIn(S::AWAITING_PAYMENT);
        $this->businessMove($order, S::CANCELLED, ['refund' => false])
            ->assertOk()->assertJsonPath('order.refundRequested', false);

        // A finished order cannot be cancelled at all, with or without the flag.
        $order = $this->orderIn(S::COMPLETED);
        $this->businessMove($order, S::CANCELLED, ['refund' => false])
            ->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
    }

    // ---- Expiry ----------------------------------------------------------

    public function test_unpaid_orders_expire_and_release_stock_and_a_second_run_changes_nothing(): void
    {
        config(['orders.payment_window_minutes' => 15]);
        $pizza = $this->product($this->shop, ['stock' => 10]);
        $line = fn (int $quantity) => [['itemId' => $pizza->id, 'quantity' => $quantity]];

        $old = $this->placeOrder($this->customer, $this->shop, $line(3))->assertCreated()->json('order.id');
        $oldDraft = $this->placeOrder($this->customer, $this->shop, $line(1), ['draft' => true])->assertCreated()->json('order.id');
        $paid = $this->placeOrder($this->customer, $this->shop, $line(2))->assertCreated()->json('order.id');
        $this->pay($paid);

        $this->travel(14)->minutes();
        $recent = $this->placeOrder($this->customer, $this->shop, $line(1))->assertCreated()->json('order.id');
        $this->assertSame(3, $this->stock($pizza));

        // Nothing is due yet.
        $this->artisan('gocha:orders-expire')->expectsOutput('orders_expired=0')->assertSuccessful();

        $this->travel(2)->minutes();
        $this->artisan('gocha:orders-expire')->expectsOutput('orders_expired=2')->assertSuccessful();

        $this->assertSame(S::EXPIRED, Order::query()->findOrFail($old)->status);
        $this->assertSame(S::EXPIRED, Order::query()->findOrFail($oldDraft)->status);
        $this->assertSame(S::PAID, Order::query()->findOrFail($paid)->status);
        $this->assertSame(S::AWAITING_PAYMENT, Order::query()->findOrFail($recent)->status);
        $this->assertSame(7, $this->stock($pizza));

        // Run again: nothing more happens.
        $transitions = CommerceTransition::query()->count();
        $this->artisan('gocha:orders-expire')->expectsOutput('orders_expired=0')->assertSuccessful();
        $this->assertFalse($this->commerce()->expireOrder($old));
        $this->assertSame(7, $this->stock($pizza));
        $this->assertSame($transitions, CommerceTransition::query()->count());

        $trail = CommerceTransition::query()->where('subject_id', $old)->orderByDesc('id')->first();
        $this->assertSame([A::SYSTEM, S::AWAITING_PAYMENT, S::EXPIRED, 'payment_window_passed'], [
            $trail->actor, $trail->from_status, $trail->to_status, $trail->reason,
        ]);

        // An expired order cannot be cancelled, submitted or moved by anyone.
        $this->actingAs($this->customer)->postJson("/api/orders/{$old}/cancel")
            ->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION')->assertJsonPath('status', S::EXPIRED);
        $this->assertSame(7, $this->stock($pizza));
    }

    // ---- Payment: only the webhook's service call ------------------------

    public function test_payment_is_idempotent_and_guarded(): void
    {
        $pizza = $this->product($this->shop, ['stock' => 5]);
        $id = $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]])
            ->assertCreated()->json('order.id');
        $commerce = $this->commerce();

        // One PaymentIntent per order.
        $this->assertSame('pi_1', $commerce->attachPaymentIntent($id, 'pi_1'));
        $this->assertSame('pi_1', $commerce->attachPaymentIntent($id, 'pi_2'));

        // Wrong amount, currency or intent: refused, nothing changes.
        $this->assertRefused('AMOUNT_MISMATCH', fn () => $commerce->markOrderPaid($id, 'pi_1', 1249, 'USD'));
        $this->assertRefused('AMOUNT_MISMATCH', fn () => $commerce->markOrderPaid($id, 'pi_1', 1250, 'EUR'));
        $this->assertRefused('PAYMENT_INTENT_MISMATCH', fn () => $commerce->markOrderPaid($id, 'pi_other', 1250, 'USD'));
        $this->assertSame(S::AWAITING_PAYMENT, Order::query()->findOrFail($id)->status);

        $this->assertSame(S::PAID, $commerce->markOrderPaid($id, 'pi_1', 1250, 'usd')->status);
        $paidAt = Order::query()->findOrFail($id)->paid_at;

        // The webhook is delivered again, and again after the business moved on.
        $this->travel(1)->minutes();
        $commerce->markOrderPaid($id, 'pi_1', 1250, 'USD');
        $this->businessMove(Order::query()->findOrFail($id), S::RECEIVED)->assertOk();
        $again = $commerce->markOrderPaid($id, 'pi_1', 1250, 'USD');
        $this->assertSame(S::RECEIVED, $again->status);
        $this->assertTrue($paidAt->equalTo($again->paid_at));
        $this->assertSame(1, CommerceTransition::query()->where('subject_id', $id)->where('to_status', S::PAID)->count());

        // The customer cannot cancel what is paid.
        $this->actingAs($this->customer)->postJson("/api/orders/{$id}/cancel")
            ->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');

        // Paid after the window passed: the stock is gone, so the money is owed back.
        $late = $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]])
            ->assertCreated()->json('order.id');
        $this->travel(20)->minutes();
        $this->assertSame(1, $commerce->expireDueOrders());
        $this->assertSame(4, $this->stock($pizza));

        $order = $this->pay($late);
        $this->assertSame(S::EXPIRED, $order->status);
        $this->assertTrue($order->needsRefund());
        $this->pay($late);
        $this->assertSame(1, CommerceTransition::query()->where('subject_id', $late)->where('reason', 'late_payment')->count());
        $this->assertSame(4, $this->stock($pizza));

        $refunded = $commerce->markOrderRefunded($late);
        $this->assertSame(S::REFUNDED, $refunded->status);
        $this->assertFalse($refunded->needsRefund());
    }

    public function test_the_dev_pay_command_refuses_outside_local_and_testing(): void
    {
        $pizza = $this->product($this->shop);
        $id = $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]])
            ->assertCreated()->json('order.id');

        $this->app->detectEnvironment(fn () => 'production');
        $this->artisan('gocha:orders-dev-pay', ['order' => $id])->assertFailed();
        $this->assertSame(S::AWAITING_PAYMENT, Order::query()->findOrFail($id)->status);

        $this->app->detectEnvironment(fn () => 'testing');
        $this->artisan('gocha:orders-dev-pay', ['order' => $id])->assertSuccessful();
        $this->assertSame(S::PAID, Order::query()->findOrFail($id)->status);
    }

    // ---- Idempotent creation --------------------------------------------

    public function test_creating_with_the_same_key_returns_the_same_order(): void
    {
        $pizza = $this->product($this->shop, ['stock' => 5]);
        $body = ['idempotencyKey' => 'checkout-0001', 'note' => 'No onions'];
        $lines = [['itemId' => $pizza->id, 'quantity' => 2]];

        $id = $this->placeOrder($this->customer, $this->shop, $lines, $body)->assertCreated()->json('order.id');

        // The retry of a request whose answer was lost.
        $this->placeOrder($this->customer, $this->shop, $lines, $body)
            ->assertOk()
            ->assertJsonPath('order.id', $id);
        // The header works too.
        $this->actingAs($this->customer)
            ->withHeaders(['Idempotency-Key' => 'checkout-0001'])
            ->postJson("/api/businesses/{$this->shop->id}/orders", ['fulfilment' => 'pickup', 'lines' => $lines, 'note' => 'No onions'])
            ->assertOk()
            ->assertJsonPath('order.id', $id);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(3, $this->stock($pizza));
        $this->assertSame(1, CommerceTransition::query()->count());

        // The same key for a different cart is a client bug, not a second order.
        $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 3]], $body)
            ->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(3, $this->stock($pizza));

        // Still the same order after it was cancelled: no second one, no stock taken.
        $this->actingAs($this->customer)->postJson("/api/orders/{$id}/cancel")->assertOk();
        $this->placeOrder($this->customer, $this->shop, $lines, $body)
            ->assertOk()->assertJsonPath('order.status', S::CANCELLED);
        $this->assertSame(5, $this->stock($pizza));

        // Keys are per customer.
        $bob = User::factory()->create();
        $other = $this->placeOrder($bob, $this->shop, $lines, $body)->assertCreated()->json('order.id');
        $this->assertNotSame($id, $other);
    }

    public function test_idempotency_keys_that_differ_only_in_case_are_two_keys(): void
    {
        $pizza = $this->product($this->shop, ['stock' => 5]);

        $upper = $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]], [
            'idempotencyKey' => 'Checkout-Key-0001',
        ])->assertCreated()->json('order.id');
        // A different cart under the lower-case key is a new order, not a reuse of the first key.
        $lower = $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 2]], [
            'idempotencyKey' => 'checkout-key-0001',
        ])->assertCreated()->json('order.id');

        $this->assertNotSame($upper, $lower);
        $this->assertSame(2, $this->stock($pizza));
        // Each key still replays its own order.
        $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]], [
            'idempotencyKey' => 'Checkout-Key-0001',
        ])->assertOk()->assertJsonPath('order.id', $upper);
    }

    public function test_refund_reasons_are_codes_from_a_fixed_set(): void
    {
        $order = $this->orderIn(S::PAID);

        try {
            $this->commerce()->markOrderRefunded($order->id, str_repeat('free text from a webhook ', 5));
            $this->fail('Expected the reason to be refused.');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame(S::PAID, $order->fresh()->status);

        $this->assertSame(S::REFUNDED, $this->commerce()->markOrderRefunded($order->id, 'dispute_lost')->status);
        $this->assertSame('dispute_lost', CommerceTransition::query()->where('subject_id', $order->id)->orderByDesc('id')->value('reason'));

        // Every code fits the audit column.
        foreach (\App\Support\CommerceReason::all() as $code) {
            $this->assertLessThanOrEqual(48, strlen($code), $code);
        }
    }

    public function test_submitting_a_draft_checks_the_business_and_blocks_again(): void
    {
        $pizza = $this->product($this->shop);
        $draft = fn () => $this->placeOrder($this->customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]], ['draft' => true])
            ->assertCreated()->json('order.id');
        $submit = fn (int $id) => $this->actingAs($this->customer)->postJson("/api/orders/{$id}/submit");

        // The business stopped taking orders since the draft was made.
        $id = $draft();
        $this->shop->forceFill(['status' => BusinessListingStatus::UNPUBLISHED])->save();
        $submit($id)->assertStatus(409)->assertJsonPath('code', 'BUSINESS_UNAVAILABLE');
        $this->assertSame(S::DRAFT, Order::query()->findOrFail($id)->status);
        $this->shop->forceFill(['status' => BusinessListingStatus::APPROVED])->save();

        // A block made since, either way.
        foreach ([[$this->owner, $this->customer], [$this->customer, $this->owner]] as [$blocker, $blocked]) {
            $id = $draft();
            $block = UserBlock::query()->create(['blocker_user_id' => $blocker->id, 'blocked_user_id' => $blocked->id]);
            $submit($id)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
            $this->assertSame(S::DRAFT, Order::query()->findOrFail($id)->status);
            $block->delete();
        }

        // Nothing in the way: it goes through.
        $submit($draft())->assertOk()->assertJsonPath('order.status', S::AWAITING_PAYMENT);
    }

    public function test_creation_is_rate_limited_and_open_unpaid_orders_are_capped(): void
    {
        $pizza = $this->product($this->shop);
        $lines = [['itemId' => $pizza->id, 'quantity' => 1]];

        config(['orders.max_open_unpaid_per_customer' => 2]);
        $this->placeOrder($this->customer, $this->shop, $lines)->assertCreated();
        $this->placeOrder($this->customer, $this->shop, $lines)->assertCreated();
        $this->placeOrder($this->customer, $this->shop, $lines)
            ->assertStatus(409)->assertJsonPath('code', 'TOO_MANY_OPEN_ORDERS');

        config(['orders.create_per_minute' => 2]);
        $bob = User::factory()->create();
        $this->placeOrder($bob, $this->shop, $lines)->assertCreated();
        $this->placeOrder($bob, $this->shop, $lines)->assertCreated();
        $this->placeOrder($bob, $this->shop, $lines)->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED');
    }

    // ---- Audit trail and the rest ---------------------------------------

    public function test_every_change_is_written_to_the_audit_trail(): void
    {
        $pizza = $this->product($this->shop);
        $id = $this->placeOrder(
            $this->customer,
            $this->shop,
            [['itemId' => $pizza->id, 'quantity' => 1]],
            ['fulfilment' => 'delivery', 'address' => '1 Main St'],
        )->assertCreated()->json('order.id');
        $this->pay($id);
        $order = Order::query()->findOrFail($id);
        foreach ([S::RECEIVED, S::PREPARING, S::OUT_FOR_DELIVERY, S::DELIVERED] as $to) {
            $this->businessMove($order, $to)->assertOk();
        }
        // A stale second tap is refused and leaves no trace.
        $this->businessMove($order, S::DELIVERED)->assertStatus(409)->assertJsonPath('code', 'ALREADY_IN_STATUS');

        $trail = CommerceTransition::query()
            ->where('subject_type', CommerceTransition::ORDER)
            ->where('subject_id', $id)
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => [$row->actor, $row->actor_user_id, $row->from_status, $row->to_status])
            ->all();

        $this->assertSame([
            [A::CUSTOMER, $this->customer->id, null, S::AWAITING_PAYMENT],
            [A::SYSTEM, null, S::AWAITING_PAYMENT, S::PAID],
            [A::BUSINESS, $this->owner->id, S::PAID, S::RECEIVED],
            [A::BUSINESS, $this->owner->id, S::RECEIVED, S::PREPARING],
            [A::BUSINESS, $this->owner->id, S::PREPARING, S::OUT_FOR_DELIVERY],
            [A::BUSINESS, $this->owner->id, S::OUT_FOR_DELIVERY, S::DELIVERED],
        ], $trail);

        $this->actingAs($this->customer)->getJson("/api/orders/{$id}")->assertOk()
            ->assertJsonCount(6, 'order.history')
            ->assertJsonPath('order.history.5.to', S::DELIVERED)
            ->assertJsonPath('order.nextStatuses', []);
    }

    public function test_the_order_chat_must_be_the_business_chat_and_account_deletion_removes_what_the_customer_typed(): void
    {
        $pizza = $this->product($this->shop);
        $lines = [['itemId' => $pizza->id, 'quantity' => 1]];
        // A personal chat with the owner is not the business chat.
        $personal = Conversation::query()->create(['type' => 'dm', 'created_by_user_id' => $this->customer->id]);
        $personal->participants()->attach([$this->customer->id, $this->owner->id]);
        // Nor is someone else's chat with this business, or the customer's chat with another business.
        $bob = User::factory()->create();
        $bobs = app(BusinessChatService::class)->start($bob, $this->shop)['conversation'];
        $elsewhere = app(BusinessChatService::class)->start($this->customer, $this->listing(User::factory()->create()))['conversation'];
        foreach ([$personal->id, $bobs->id, $elsewhere->id, 999999] as $wrong) {
            $this->placeOrder($this->customer, $this->shop, $lines, ['conversationId' => $wrong])
                ->assertStatus(422)->assertJsonPath('code', 'INVALID_CONVERSATION');
        }

        $chat = app(BusinessChatService::class)->start($this->customer, $this->shop)['conversation'];
        $id = $this->placeOrder($this->customer, $this->shop, $lines, [
            'conversationId' => $chat->id,
            'fulfilment' => 'delivery',
            'address' => '1 Main St',
            'note' => 'Ring twice',
        ])->assertCreated()->assertJsonPath('order.conversationId', $chat->id)->json('order.id');

        app(AccountDeletionService::class)->delete($this->customer);

        $order = Order::query()->findOrFail($id);
        $this->assertNull($order->customer_user_id);
        $this->assertNull($order->delivery_address);
        $this->assertNull($order->customer_note);
        $this->assertSame(1250, $order->total_minor);
    }
}
