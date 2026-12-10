<?php

namespace Tests\Feature;

use App\Events\Chat\ConversationUpdated;
use App\Events\Chat\MessageCreated;
use App\Events\Chat\MessageDeleted;
use App\Events\Chat\MessageUpdated;
use App\Events\Chat\ReceiptUpdated;
use App\Events\Chat\UserTyping;
use App\Models\Conversation;
use App\Models\User;
use App\Models\UserBlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Realtime channel authorisation and event fan-out (docs/design/realtime.md).
 */
class RealtimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_participants_can_join_a_conversation_channel(): void
    {
        [$alice, $bob, , $conversationId] = $this->group();
        $stranger = User::factory()->create();
        $this->useSigningBroadcaster();

        $this->channelAuth($alice, "private-conversation.{$conversationId}")
            ->assertOk()
            ->assertJsonStructure(['auth']);
        $this->channelAuth($bob, "private-conversation.{$conversationId}")->assertOk();

        $this->channelAuth($stranger, "private-conversation.{$conversationId}")->assertForbidden();
        $this->channelAuth($stranger, 'private-conversation.999999')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-conversation.{$conversationId}",
        ])->assertUnauthorized();
    }

    public function test_a_user_channel_belongs_to_that_user_only(): void
    {
        $this->useSigningBroadcaster();
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $this->channelAuth($alice, "private-user.{$alice->id}")->assertOk();
        $this->channelAuth($bob, "private-user.{$alice->id}")->assertForbidden();
    }

    public function test_a_blocked_direct_chat_channel_is_closed_both_ways(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversationId = $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');
        $this->useSigningBroadcaster();

        $this->channelAuth($bob, "private-conversation.{$conversationId}")->assertOk();

        UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $bob->id]);

        $this->channelAuth($alice, "private-conversation.{$conversationId}")->assertForbidden();
        $this->channelAuth($bob, "private-conversation.{$conversationId}")->assertForbidden();
    }

    public function test_only_the_owner_can_join_a_broadcast_list_channel(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $broadcastId = $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => [$bob->id],
        ])->json('conversation.id');
        $this->useSigningBroadcaster();

        $this->channelAuth($alice, "private-conversation.{$broadcastId}")->assertOk();
        $this->channelAuth($bob, "private-conversation.{$broadcastId}")->assertForbidden();
    }

    public function test_a_new_message_reaches_members_but_never_a_blocked_one(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->group();
        // Carol blocked the sender: the rule works in both directions.
        UserBlock::query()->create(['blocker_user_id' => $carol->id, 'blocked_user_id' => $alice->id]);
        $this->fakeChatEvents();

        $sent = $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", [
            'text' => 'Hello group',
        ])->assertCreated()->json('message');

        $events = Event::dispatched(MessageCreated::class)->map(fn (array $args) => $args[0]);
        $recipients = $events->flatMap(fn (MessageCreated $event) => $event->userIds)->sort()->values()->all();
        $this->assertSame([$alice->id, $bob->id], $recipients);

        $toSender = $events->first(fn (MessageCreated $event) => in_array($alice->id, $event->userIds, true));
        $toBob = $events->first(fn (MessageCreated $event) => in_array($bob->id, $event->userIds, true));

        // The event carries the same object the API returned to the sender.
        $this->assertSame($sent, $toSender->payload['message']);
        $this->assertSame((int) $conversationId, $toSender->payload['conversationId']);
        $this->assertSame(1, $toSender->payload['sequence']);

        // And each recipient gets it from their own point of view.
        $this->assertSame(array_keys($sent), array_keys($toBob->payload['message']));
        $this->assertFalse($toBob->payload['message']['isOutgoing']);
        $this->assertSame('Hello group', $toBob->payload['message']['text']);

        $this->assertSame(
            ["private-user.{$bob->id}"],
            array_map(fn ($channel) => $channel->name, $toBob->broadcastOn()),
        );
        $this->assertSame('message.created', $toBob->broadcastAs());
    }

    public function test_a_broadcast_list_message_is_delivered_through_each_private_chat(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $broadcastId = $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => [$bob->id],
        ])->json('conversation.id');
        $this->fakeChatEvents();

        $this->actingAs($alice)->postJson("/api/conversations/{$broadcastId}/messages", [
            'text' => 'Sale today',
        ])->assertCreated();

        $events = Event::dispatched(MessageCreated::class)->map(fn (array $args) => $args[0]);

        // Bob never hears about the list itself, only about his private chat with Alice.
        $forBob = $events->filter(fn (MessageCreated $event) => in_array($bob->id, $event->userIds, true));
        $this->assertCount(1, $forBob);
        $this->assertNotSame((int) $broadcastId, $forBob->first()->payload['conversationId']);

        $onList = $events->filter(fn (MessageCreated $event) => $event->payload['conversationId'] === (int) $broadcastId);
        $this->assertSame([$alice->id], $onList->flatMap(fn (MessageCreated $event) => $event->userIds)->values()->all());
    }

    public function test_deleting_a_message_tells_the_right_people(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->group();
        $first = $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'One'])
            ->json('message.id');
        $second = $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'Two'])
            ->json('message.id');
        $this->fakeChatEvents();

        // Delete for me: only the actor's own devices.
        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/messages/{$first}/delete", [
            'scope' => 'me',
        ])->assertOk();

        Event::assertDispatchedTimes(MessageDeleted::class, 1);
        Event::assertDispatched(MessageDeleted::class, fn (MessageDeleted $event) => $event->userIds === [$bob->id]
            && $event->payload['messageId'] === (string) $first
            && $event->payload['scope'] === 'me');

        // Delete for everyone: every member.
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages/{$second}/delete", [
            'scope' => 'everyone',
        ])->assertOk();

        Event::assertDispatched(MessageDeleted::class, function (MessageDeleted $event) use ($alice, $bob, $carol, $second) {
            $userIds = $event->userIds;
            sort($userIds);

            return $event->payload['scope'] === 'everyone'
                && $event->payload['messageId'] === (string) $second
                && $event->payload['sequence'] === 2
                && $userIds === [$alice->id, $bob->id, $carol->id];
        });
    }

    public function test_acting_on_a_group_post_sends_each_member_their_own_view(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->group();
        $dave = User::factory()->create();
        $conversation = Conversation::query()->findOrFail($conversationId);
        $conversation->participants()->attach($dave->id);
        // Dave and the poster are blocked: he must not get the post over the socket.
        UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $dave->id]);

        $messageId = $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", [
            'type' => 'offer',
            'title' => 'Free chair',
        ])->assertCreated()->json('message.id');
        $this->fakeChatEvents();

        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/messages/{$messageId}/act", [
            'action' => 'claim',
        ])->assertOk();

        $events = Event::dispatched(MessageUpdated::class)->map(fn (array $args) => $args[0]);
        $recipients = $events->flatMap(fn (MessageUpdated $event) => $event->userIds)->sort()->values()->all();
        $this->assertSame([$alice->id, $bob->id, $carol->id], $recipients);

        $viewOf = fn (User $user) => $events
            ->first(fn (MessageUpdated $event) => in_array($user->id, $event->userIds, true))
            ->payload['message']['post']['offer'];

        $this->assertSame('taken', $viewOf($carol)['status']);
        $this->assertTrue($viewOf($bob)['myClaimed']);
        $this->assertFalse($viewOf($carol)['myClaimed']);
        $this->assertTrue($viewOf($alice)['canRelease']);
        $this->assertFalse($viewOf($bob)['canRelease']);
        $this->assertSame('message.updated', $events->first()->broadcastAs());
    }

    private function useSigningBroadcaster(): void
    {
        // The null driver used in tests approves everything. A Pusher-protocol driver
        // runs the real channel rules; signing is local, so nothing leaves the machine.
        // Call this after the test data exists: with this driver a broadcast would try
        // to reach a real server.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);

        require base_path('routes/channels.php');
    }

    private function channelAuth(User $user, string $channel)
    {
        return $this->actingAs($user)->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channel,
        ]);
    }

    private function fakeChatEvents(): void
    {
        // Only the chat events: faking everything would also switch off model events.
        Event::fake([
            MessageCreated::class,
            MessageUpdated::class,
            MessageDeleted::class,
            ConversationUpdated::class,
            ReceiptUpdated::class,
            UserTyping::class,
        ]);
    }

    private function group(): array
    {
        $alice = User::factory()->create(['name' => 'Alice Owner']);
        $bob = User::factory()->create(['name' => 'Bob Member']);
        $carol = User::factory()->create(['name' => 'Carol Member']);

        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Neighbours',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->json('conversation.id');

        return [$alice, $bob, $carol, $conversationId];
    }
}
