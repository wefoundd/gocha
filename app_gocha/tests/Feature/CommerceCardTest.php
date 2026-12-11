<?php

namespace Tests\Feature;

use App\Events\Chat\MessageUpdated;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Business\BusinessChatService;
use App\Services\Commerce\CommerceCards;
use App\Services\Commerce\CommerceService;
use App\Services\Push\PushMessage;
use App\Services\Push\PushSender;
use App\Services\Push\PushTokenRegistry;
use App\Support\OrderActor;
use App\Support\OrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\CommerceFixtures;
use Tests\Support\FakePushSender;
use Tests\TestCase;

/**
 * Order and reservation cards in business chats (3-11, docs/design/orders.md
 * section 10): one card per order, the card per viewer and status, the type
 * kept out of other chats, realtime and push on every move, and what the
 * chat list and pushes are allowed to say.
 */
class CommerceCardTest extends TestCase
{
    use CommerceFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $customer;

    private BusinessListing $shop;

    private Conversation $chat;

    private CatalogItem $pizza;

    private FakePushSender $push;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'orders.create_per_minute' => 1000,
            'orders.max_open_unpaid_per_customer' => 1000,
            'gocha.push.enabled' => true,
            'gocha.push.collapse_seconds' => 0,
        ]);
        $this->push = new FakePushSender;
        $this->app->instance(PushSender::class, $this->push);

        $this->owner = User::factory()->create(['name' => 'Olive Owner']);
        $this->customer = User::factory()->create(['name' => 'Casey Customer']);
        $this->shop = $this->listing($this->owner);
        $this->shop->forceFill(['name' => 'Luigi Pizza'])->save();
        $this->chat = app(BusinessChatService::class)->start($this->customer, $this->shop)['conversation'];
        $this->pizza = $this->product($this->shop, ['name' => 'Secret Truffle Pizza', 'price_minor' => 1100]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function order(array $overrides = [], int $quantity = 2): \Illuminate\Testing\TestResponse
    {
        return $this->placeOrder($this->customer, $this->shop, [['itemId' => $this->pizza->id, 'quantity' => $quantity]], array_merge([
            'conversationId' => $this->chat->id,
            'fulfilment' => 'delivery',
            'address' => '12 Hidden Lane',
            'note' => 'Ring twice please',
        ], $overrides));
    }

    private function cardMessage(int $orderId): Message
    {
        return Message::query()->findOrFail(Order::query()->findOrFail($orderId)->message_id);
    }

    /** The card as $viewer gets it from the message list. */
    private function cardFor(User $viewer, ?int $messageId = null): array
    {
        $messages = $this->actingAs($viewer)->getJson("/api/conversations/{$this->chat->id}/messages")->assertOk()->json('messages');
        $message = collect($messages)->first(fn (array $row) => in_array($row['type'], ['order', 'reservation'], true)
            && ($messageId === null || (int) $row['id'] === $messageId));
        $this->assertNotNull($message, 'no card in the chat');

        return $message['card'];
    }

    private function device(User $user, string $deviceId): void
    {
        app(PushTokenRegistry::class)->register($user, $deviceId, 'ios', 'fcm-token-of-'.$deviceId, '1.0.2');
    }

    private function ownerMove(int $orderId, string $to, array $extra = [])
    {
        return $this->actingAs($this->owner)->postJson(
            "/api/businesses/mine/{$this->shop->id}/orders/{$orderId}/transition",
            array_merge(['to' => $to], $extra),
        );
    }

    // ---- One card per order ---------------------------------------------

    public function test_an_order_in_a_business_chat_posts_one_card_and_a_replay_posts_none(): void
    {
        $key = 'key-'.Str::random(12);
        $first = $this->order(['idempotencyKey' => $key])->assertCreated();
        $this->order(['idempotencyKey' => $key])->assertOk();

        $cards = Message::query()->where('conversation_id', $this->chat->id)->where('type', 'order')->get();
        $this->assertCount(1, $cards);
        $this->assertSame((int) $this->customer->id, (int) $cards[0]->sender_user_id);
        $this->assertSame((int) $cards[0]->id, (int) Order::query()->findOrFail($first->json('order.id'))->message_id);
        $this->assertSame('2 items · $22.00', $cards[0]->body);
        $this->assertSame(['commerce' => ['kind' => 'order', 'id' => (int) $first->json('order.id')]], $cards[0]->metadata);

        // The owner has one unread message; the customer none.
        $this->assertSame(1, (int) ConversationParticipant::query()->where('conversation_id', $this->chat->id)->where('user_id', $this->owner->id)->value('unread_count'));
        $this->assertSame(0, (int) ConversationParticipant::query()->where('conversation_id', $this->chat->id)->where('user_id', $this->customer->id)->value('unread_count'));
    }

    public function test_an_order_without_a_chat_posts_no_card(): void
    {
        $this->order(['conversationId' => null])->assertCreated();

        $this->assertSame(0, Message::query()->where('type', 'order')->count());
    }

    public function test_the_chat_list_preview_says_order_items_and_total(): void
    {
        $this->order()->assertCreated();

        $ownerRow = collect($this->actingAs($this->owner)->getJson('/api/conversations')->json('conversations'))
            ->firstWhere('id', $this->chat->id);
        $customerRow = collect($this->actingAs($this->customer)->getJson('/api/conversations')->json('conversations'))
            ->firstWhere('id', $this->chat->id);

        $this->assertSame('Order: 2 items · $22.00', $ownerRow['preview']);
        $this->assertSame('You: Order: 2 items · $22.00', $customerRow['preview']);
    }

    public function test_the_reservation_preview_says_the_day_and_time_where_it_was_booked(): void
    {
        $haircut = $this->service($this->shop, ['name' => 'Private Colour Session']);
        // A Friday, 19:30 in UTC+02:00.
        $startsAt = now()->next('Friday')->addWeek()->setTime(17, 30)->utc();
        $local = $startsAt->copy()->setTimezone('+02:00')->format('Y-m-d\TH:i:s').'+02:00';

        $this->actingAs($this->customer)->postJson("/api/businesses/{$this->shop->id}/reservations", [
            'idempotencyKey' => 'res-'.Str::random(10),
            'itemId' => $haircut->id,
            'startsAt' => $local,
            'partySize' => 2,
            'conversationId' => $this->chat->id,
        ])->assertCreated();

        $row = collect($this->actingAs($this->owner)->getJson('/api/conversations')->json('conversations'))
            ->firstWhere('id', $this->chat->id);
        $this->assertSame('Reservation: Fri 7:30 PM', $row['preview']);

        $card = $this->cardFor($this->owner);
        $this->assertSame('reservation', $card['type']);
        $this->assertSame('Private Colour Session', $card['title']);
        $this->assertStringStartsWith('Fri, ', $card['rows'][0]['text']);
        $this->assertStringEndsWith('· 7:30 PM', $card['rows'][0]['text']);
        $this->assertSame($startsAt->toIso8601String(), $card['subject']['startsAt']);
    }

    // ---- Kept out of other chats ----------------------------------------

    public function test_order_and_reservation_types_are_refused_outside_business_chats(): void
    {
        $friend = User::factory()->create();
        $dm = (int) $this->actingAs($this->customer)->postJson('/api/conversations', ['participantUserId' => $friend->id])->json('conversation.id');
        $group = (int) $this->actingAs($this->customer)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Pizza night', 'participantUserIds' => [$friend->id],
        ])->json('conversation.id');

        foreach (['order', 'reservation'] as $type) {
            foreach ([$dm, $group] as $conversationId) {
                $this->actingAs($this->customer)
                    ->postJson("/api/conversations/{$conversationId}/messages", ['type' => $type, 'text' => 'x'])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'BUSINESS_CHAT_ONLY');
            }
            // Even in the business chat a card is only written by the order API.
            $this->actingAs($this->customer)
                ->postJson("/api/conversations/{$this->chat->id}/messages", ['type' => $type, 'text' => 'x'])
                ->assertStatus(422)
                ->assertJsonPath('code', 'USE_ORDER_API');
        }

        // The order API refuses a chat that is not this customer's business chat.
        $this->order(['conversationId' => $group])->assertStatus(422)->assertJsonPath('code', 'INVALID_CONVERSATION');
        $this->order(['conversationId' => $dm])->assertStatus(422)->assertJsonPath('code', 'INVALID_CONVERSATION');
        $this->assertSame(0, Message::query()->whereIn('type', ['order', 'reservation'])->count());
    }

    public function test_a_card_cannot_be_deleted_for_everyone(): void
    {
        $orderId = (int) $this->order()->json('order.id');
        $message = $this->cardMessage($orderId);

        $this->actingAs($this->customer)
            ->postJson("/api/conversations/{$this->chat->id}/messages/{$message->id}/delete", ['scope' => 'everyone'])
            ->assertStatus(422);
        $this->actingAs($this->customer)
            ->postJson("/api/conversations/{$this->chat->id}/messages/{$message->id}/delete", ['scope' => 'me'])
            ->assertOk();
        $this->assertNull($message->fresh()->deleted_at);
    }

    // ---- The card per viewer and status ---------------------------------

    public function test_awaiting_payment_card_for_customer_and_owner(): void
    {
        $orderId = (int) $this->order()->json('order.id');

        $customer = $this->cardFor($this->customer);
        $this->assertSame('order', $customer['type']);
        $this->assertSame('2× Secret Truffle Pizza', $customer['title']);
        $this->assertSame('awaiting_payment', $customer['statusBadge']['key']);
        $this->assertSame('warning', $customer['statusBadge']['tone']);
        $this->assertSame(['price', 'location', 'info'], array_column($customer['rows'], 'icon'));
        $this->assertSame('$22.00', $customer['rows'][0]['text']);
        $this->assertSame('pay', $customer['primaryAction']['id']);
        $this->assertFalse($customer['primaryAction']['enabled'], 'Pay stays disabled while payments are off');
        $this->assertSame('card.order.paymentsSoon', $customer['footnote']['labelKey']);
        $this->assertSame('cancel', $customer['secondaryAction']['id']);
        $this->assertSame(['kind' => 'order', 'id' => $orderId, 'role' => 'customer', 'paymentOrderId' => $orderId], array_intersect_key(
            $customer['subject'],
            array_flip(['kind', 'id', 'role', 'paymentOrderId']),
        ));

        $owner = $this->cardFor($this->owner);
        $this->assertNull($owner['primaryAction']);
        $this->assertSame('cancel', $owner['secondaryAction']['id']);
        $this->assertSame('card.order.waitingForPayment', $owner['footnote']['labelKey']);
        $this->assertSame('owner', $owner['subject']['role']);
        $this->assertNull($owner['subject']['paymentOrderId']);

        config(['orders.payments_enabled' => true]);
        // 3-14: an order made while payments were off has no payment terms and stays unpayable.
        $this->assertFalse($this->cardFor($this->customer)['primaryAction']['enabled']);
        \App\Models\Order::query()->whereKey($orderId)->update(['stripe_account_id' => 'acct_card_test']);
        $this->assertTrue($this->cardFor($this->customer)['primaryAction']['enabled']);
        $this->assertSame(['enabled' => true], $this->getJson('/api/meta')->json('payments'));
    }

    public function test_paid_order_card_is_a_receipt_and_owner_gets_the_next_step(): void
    {
        $orderId = (int) $this->order(['fulfilment' => 'pickup', 'address' => null])->json('order.id');
        $this->pay($orderId);

        $customer = $this->cardFor($this->customer);
        $this->assertSame('paid', $customer['statusBadge']['key']);
        $this->assertNull($customer['primaryAction']);
        $this->assertNull($customer['secondaryAction'], 'no customer cancel once paid');
        $this->assertSame('card.order.receipt', $customer['footnote']['labelKey']);
        $this->assertSame(['number' => $orderId], $customer['footnote']['params']);
        $this->assertSame('2× Secret Truffle Pizza · $22.00', $customer['body']);
        $this->assertFalse($customer['compact']);

        $owner = $this->cardFor($this->owner);
        $this->assertSame(['transition', 'received'], [$owner['primaryAction']['id'], $owner['primaryAction']['choice']]);
        $this->assertSame('card.order.decline', $owner['secondaryAction']['labelKey']);
        $this->assertFalse($owner['subject']['keepPaymentAllowed']);

        // Through the steps: the owner always gets exactly the next one.
        $expected = [
            OrderStatus::RECEIVED => OrderStatus::PREPARING,
            OrderStatus::PREPARING => OrderStatus::READY,
            OrderStatus::READY => OrderStatus::COMPLETED,
        ];
        foreach ($expected as $to => $next) {
            $this->ownerMove($orderId, $to)->assertOk();
            $card = $this->cardFor($this->owner);
            $this->assertSame($to, $card['statusBadge']['key']);
            $this->assertSame($next, $card['primaryAction']['choice']);
            // Keeping the money on a cancel: only from ready (pickup) / out for delivery.
            $this->assertSame($to === OrderStatus::READY, $card['subject']['keepPaymentAllowed']);
        }

        $this->ownerMove($orderId, OrderStatus::COMPLETED)->assertOk();
        $done = $this->cardFor($this->owner);
        $this->assertNull($done['primaryAction']);
        $this->assertNull($done['secondaryAction']);
        $this->assertSame('success', $done['statusBadge']['tone']);
        $this->assertSame('card.order.receipt', $this->cardFor($this->customer)['footnote']['labelKey']);
    }

    public function test_delivery_steps_and_an_unpaid_cancel_is_compact(): void
    {
        $paidId = (int) $this->order()->json('order.id');
        $this->pay($paidId);
        $this->ownerMove($paidId, 'received')->assertOk();
        $this->ownerMove($paidId, 'preparing')->assertOk();
        $paidMessage = (int) $this->cardMessage($paidId)->id;
        $this->assertSame('out_for_delivery', $this->cardFor($this->owner, $paidMessage)['primaryAction']['choice']);
        $this->ownerMove($paidId, 'out_for_delivery')->assertOk();
        $card = $this->cardFor($this->owner, $paidMessage);
        $this->assertSame('delivered', $card['primaryAction']['choice']);
        $this->assertTrue($card['subject']['keepPaymentAllowed']);

        $unpaidId = (int) $this->order()->json('order.id');
        $this->actingAs($this->customer)->postJson("/api/orders/{$unpaidId}/cancel")->assertOk();
        $cancelled = $this->cardFor($this->customer, (int) $this->cardMessage($unpaidId)->id);
        $this->assertTrue($cancelled['compact']);
        $this->assertSame('cancelled', $cancelled['statusBadge']['key']);
        $this->assertNull($cancelled['primaryAction']);
    }

    public function test_reservation_card_actions_per_viewer(): void
    {
        $service = $this->service($this->shop, ['name' => 'Cut']);
        $id = (int) $this->actingAs($this->customer)->postJson("/api/businesses/{$this->shop->id}/reservations", [
            'idempotencyKey' => 'res-'.Str::random(10),
            'itemId' => $service->id,
            'startsAt' => now()->addDays(2)->startOfHour()->toIso8601String(),
            'conversationId' => $this->chat->id,
        ])->assertCreated()->json('reservation.id');

        $owner = $this->cardFor($this->owner);
        $this->assertSame(['transition', 'confirmed'], [$owner['primaryAction']['id'], $owner['primaryAction']['choice']]);
        $this->assertSame(['transition', 'declined'], [$owner['secondaryAction']['id'], $owner['secondaryAction']['choice']]);
        $this->assertSame('requested', $owner['statusBadge']['key']);

        $customer = $this->cardFor($this->customer);
        $this->assertNull($customer['primaryAction']);
        $this->assertSame('cancel', $customer['secondaryAction']['id']);
        $this->assertSame('card.reservation.waiting', $customer['footnote']['labelKey']);

        $this->actingAs($this->owner)->postJson("/api/businesses/mine/{$this->shop->id}/reservations/{$id}/transition", ['to' => 'confirmed'])->assertOk();
        $confirmed = $this->cardFor($this->owner);
        $this->assertNull($confirmed['primaryAction'], 'nothing to complete before it starts');
        $this->assertSame('cancel', $confirmed['secondaryAction']['id']);

        $this->travel(3)->days();
        $started = $this->cardFor($this->owner);
        $this->assertSame('completed', $started['primaryAction']['choice']);
        $this->assertSame('no_show', $started['secondaryAction']['choice']);
        $this->assertSame(['cancel'], array_column($started['extraActions'], 'id'));
        $this->assertNull($this->cardFor($this->customer)['secondaryAction'], 'a started booking is not the customer\'s to cancel');
    }

    // ---- Realtime and push on moves -------------------------------------

    public function test_a_move_updates_the_card_for_both_and_pushes_the_other_party(): void
    {
        $this->device($this->owner, 'device-owner-0001');
        $this->device($this->customer, 'device-cust-00001');
        $orderId = (int) $this->order()->json('order.id');
        $messageId = (int) $this->cardMessage($orderId)->id;

        // The new card: the owner is told, the customer (who placed it) is not.
        $this->assertSame([$this->owner->id], $this->push->accountIds());
        $this->assertSame('Casey Customer', $this->push->sent[0]->title);
        $this->assertSame('Order: 2 items · $22.00', $this->push->sent[0]->body);

        $this->pay($orderId);
        $this->push->sent = [];
        Event::fake([MessageUpdated::class]);

        $this->ownerMove($orderId, 'received')->assertOk();

        Event::assertDispatched(MessageUpdated::class, function (MessageUpdated $event) use ($messageId) {
            $payload = $event->broadcastWith();

            return $payload['reason'] === 'order'
                && (int) $payload['message']['id'] === $messageId
                && $payload['message']['card']['statusBadge']['key'] === 'received';
        });
        $updatedFor = [];
        Event::assertDispatched(MessageUpdated::class, function (MessageUpdated $event) use (&$updatedFor) {
            $updatedFor = array_merge($updatedFor, $event->userIds);

            return true;
        });
        sort($updatedFor);
        $this->assertSame([$this->owner->id, $this->customer->id], $updatedFor);

        // Only the customer hears about the owner's move.
        $this->assertSame([$this->customer->id], $this->push->accountIds());
        $this->assertSame('Luigi Pizza', $this->push->sent[0]->title);
        $this->assertSame('Order: Accepted', $this->push->sent[0]->body);
        $this->assertSame((string) $messageId, $this->push->sent[0]->data()['messageId']);

        // A customer's cancel tells the owner; a stale second tap tells nobody.
        $otherId = (int) $this->order()->json('order.id');
        $this->push->sent = [];
        $this->actingAs($this->customer)->postJson("/api/orders/{$otherId}/cancel")->assertOk();
        $this->assertSame([$this->owner->id], $this->push->accountIds());
        $this->assertSame('Order: Cancelled', $this->push->sent[0]->body);
        $this->push->sent = [];
        $this->actingAs($this->customer)->postJson("/api/orders/{$otherId}/cancel")->assertStatus(409);
        $this->assertSame([], $this->push->sent);
    }

    public function test_reservation_moves_push_and_expiry_tells_only_the_customer(): void
    {
        $this->device($this->owner, 'device-owner-0001');
        $this->device($this->customer, 'device-cust-00001');
        $service = $this->service($this->shop);
        $id = (int) $this->actingAs($this->customer)->postJson("/api/businesses/{$this->shop->id}/reservations", [
            'idempotencyKey' => 'res-'.Str::random(10),
            'itemId' => $service->id,
            'startsAt' => now()->addDays(2)->startOfHour()->toIso8601String(),
            'conversationId' => $this->chat->id,
        ])->json('reservation.id');
        $this->push->sent = [];

        $this->actingAs($this->owner)->postJson("/api/businesses/mine/{$this->shop->id}/reservations/{$id}/transition", ['to' => 'confirmed'])->assertOk();
        $this->assertSame([$this->customer->id], $this->push->accountIds());
        $this->assertSame('Reservation: Confirmed', $this->push->sent[0]->body);

        // An unpaid order that runs out of time: the customer is told, the owner is not pinged.
        $orderId = (int) $this->order()->json('order.id');
        $this->push->sent = [];
        $this->travel(20)->minutes();
        app(CommerceService::class)->expireDueOrders();
        $this->assertSame([$this->customer->id], $this->push->accountIds());
        $this->assertSame('Order: Expired', $this->push->sent[0]->body);
        $this->assertSame('expired', $this->cardFor($this->owner, (int) $this->cardMessage($orderId)->id)['statusBadge']['key']);
    }

    public function test_recipients_follow_who_moved_it(): void
    {
        $this->assertSame([7], CommerceCards::recipients(OrderActor::CUSTOMER, 'cancelled', 3, 7));
        $this->assertSame([3], CommerceCards::recipients(OrderActor::BUSINESS, 'preparing', 3, 7));
        $this->assertSame([3], CommerceCards::recipients(OrderActor::SYSTEM, 'expired', 3, 7));
        $this->assertSame([3, 7], CommerceCards::recipients(OrderActor::SYSTEM, 'paid', 3, 7));
        // A deleted customer or business: nobody to tell on that side.
        $this->assertSame([], CommerceCards::recipients(OrderActor::BUSINESS, 'cancelled', null, 7));
    }

    // ---- What pushes may say --------------------------------------------

    public function test_card_pushes_never_carry_items_address_or_note(): void
    {
        $this->device($this->owner, 'device-owner-0001');
        $this->device($this->customer, 'device-cust-00001');
        $orderId = (int) $this->order()->json('order.id');
        $this->pay($orderId);
        foreach (['received', 'preparing', 'out_for_delivery'] as $to) {
            $this->ownerMove($orderId, $to)->assertOk();
        }
        $this->ownerMove($orderId, 'cancelled', ['refund' => false])->assertOk();

        $this->assertGreaterThanOrEqual(5, count($this->push->sent));
        foreach ($this->push->sent as $push) {
            /** @var PushMessage $push */
            $text = $push->title.' '.$push->body.' '.json_encode($push->data());
            foreach (['Secret', 'Truffle', '12 Hidden Lane', 'Hidden Lane', 'Ring twice'] as $secret) {
                $this->assertStringNotContainsString($secret, $text);
            }
        }

        // A hidden chat gets the generic words only.
        ConversationParticipant::query()->where('conversation_id', $this->chat->id)->where('user_id', $this->customer->id)->update(['is_hidden' => true]);
        $this->push->sent = [];
        $other = (int) $this->order()->json('order.id');
        $this->pay($other);
        $this->ownerMove($other, 'received')->assertOk();
        $toCustomer = $this->push->sentTo($this->customer->id);
        $this->assertNotEmpty($toCustomer);
        foreach ($toCustomer as $push) {
            $this->assertSame('Gocha', $push->title);
            $this->assertSame('New message', $push->body);
            $this->assertTrue($push->contentHidden);
        }
    }

    public function test_a_muted_chat_gets_no_status_push(): void
    {
        $this->device($this->customer, 'device-cust-00001');
        ConversationParticipant::query()->where('conversation_id', $this->chat->id)->where('user_id', $this->customer->id)->update(['is_muted' => true]);
        $orderId = (int) $this->order()->json('order.id');
        $this->pay($orderId);
        $this->push->sent = [];

        $this->ownerMove($orderId, 'received')->assertOk();

        $this->assertSame([], $this->push->sentTo($this->customer->id));
    }

    public function test_a_closed_chat_takes_no_order(): void
    {
        $this->shop->forceFill(['chat_enabled' => false])->save();

        $this->order()->assertStatus(403)->assertJsonPath('code', 'BUSINESS_CHAT_UNAVAILABLE');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Reservation::query()->count());
    }
}
