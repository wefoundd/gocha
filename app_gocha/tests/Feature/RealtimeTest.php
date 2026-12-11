<?php

namespace Tests\Feature;

use App\Events\Chat\ConversationUpdated;
use App\Events\Chat\MessageCreated;
use App\Events\Chat\MessageDeleted;
use App\Events\Chat\MessageUpdated;
use App\Events\Chat\ReceiptUpdated;
use App\Events\Chat\UserChannelEvent;
use App\Events\Chat\UserTyping;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Chat\ChatRealtime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

/**
 * Realtime channel authorisation and event audiences (docs/design/realtime.md).
 */
class RealtimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_channel_belongs_to_that_user_only(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->useSigningBroadcaster();

        $this->channelAuth($alice, "private-user.{$alice->id}")
            ->assertOk()
            ->assertJsonStructure(['auth']);
        $this->channelAuth($bob, "private-user.{$alice->id}")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-user.{$alice->id}",
        ])->assertUnauthorized();
    }

    public function test_there_is_no_shared_conversation_channel_to_join(): void
    {
        [$alice, , , $conversationId] = $this->group();
        $this->useSigningBroadcaster();

        // Not even for a member: every event is addressed to users by the server.
        $this->channelAuth($alice, "private-conversation.{$conversationId}")->assertForbidden();
        $this->channelAuth($alice, "conversation.{$conversationId}")->assertForbidden();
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

        $events = $this->dispatched(MessageCreated::class);
        $this->assertSame([$alice->id, $bob->id], $this->recipients($events));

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

    public function test_a_member_who_left_a_group_gets_nothing_more(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->group();
        ConversationParticipant::query()
            ->where('conversation_id', $conversationId)
            ->where('user_id', $carol->id)
            ->delete();
        $this->fakeChatEvents();

        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'After Carol'])
            ->assertCreated();
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/typing", ['typing' => true])
            ->assertOk();
        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/read")->assertOk();

        foreach ([MessageCreated::class, UserTyping::class, ReceiptUpdated::class, ConversationUpdated::class] as $event) {
            $this->assertNotContains($carol->id, $this->recipients($this->dispatched($event)), $event);
        }
        $this->assertSame([$alice->id, $bob->id], $this->recipients($this->dispatched(MessageCreated::class)));
    }

    public function test_a_disabled_member_gets_nothing_more_on_a_socket_still_open(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->group();
        $message = Message::query()->create([
            'conversation_id' => $conversationId, 'sender_user_id' => $alice->id, 'type' => 'text', 'body' => 'Before', 'sequence' => 99,
        ]);
        // Disabled by an admin (3-17). Their socket may still be subscribed; only the server's audience stops it.
        app(\App\Services\Auth\UserDisableService::class)->disable($carol, null, 'Spam');
        $this->fakeChatEvents();

        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'After Carol'])
            ->assertCreated();
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/typing", ['typing' => true])->assertOk();
        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/read")->assertOk();
        $realtime = app(ChatRealtime::class);
        $realtime->messageUpdated($message);                                       // commerce card updates go through here
        $realtime->messageDeleted(Conversation::query()->findOrFail($conversationId), $message, $alice, 'everyone');
        $realtime->conversationChanged(Conversation::query()->findOrFail($conversationId), 'preferences', [$carol->id, $bob->id]);

        foreach ([MessageCreated::class, MessageUpdated::class, MessageDeleted::class, UserTyping::class, ReceiptUpdated::class, ConversationUpdated::class] as $event) {
            $this->assertNotEmpty($this->dispatched($event), $event);
            $this->assertNotContains($carol->id, $this->recipients($this->dispatched($event)), $event);
        }
        $this->assertSame([$alice->id, $bob->id], $this->recipients($this->dispatched(MessageCreated::class)));
        $this->assertContains($bob->id, $this->recipients($this->dispatched(ConversationUpdated::class)));
    }

    public function test_someone_removed_from_a_broadcast_list_is_told_nothing(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $broadcastId = $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => [$bob->id],
        ])->json('conversation.id');
        $this->fakeChatEvents();

        $this->actingAs($alice)->deleteJson("/api/conversations/{$broadcastId}/participants/{$bob->id}")->assertOk();

        // A recipient must never learn that the list exists, not even by its id.
        $events = $this->dispatched(ConversationUpdated::class);
        $this->assertSame([$alice->id], $this->recipients($events));
        $this->assertSame(['participants'], $events->map(fn (ConversationUpdated $event) => $event->payload['reason'])->all());
    }

    public function test_a_broadcast_list_message_is_delivered_through_each_private_chat(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $carol = User::factory()->create();
        $blocked = User::factory()->create();
        $broadcastId = $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => [$bob->id, $carol->id, $blocked->id],
        ])->json('conversation.id');
        UserBlock::query()->create(['blocker_user_id' => $blocked->id, 'blocked_user_id' => $alice->id]);
        $this->fakeChatEvents();

        $this->actingAs($alice)->postJson("/api/conversations/{$broadcastId}/messages", [
            'text' => 'Sale today',
        ])->assertCreated();

        $events = $this->dispatched(MessageCreated::class);

        // A recipient never hears about the list itself, only about their private chat.
        foreach ([$bob, $carol] as $recipient) {
            $own = $events->filter(fn (MessageCreated $event) => in_array($recipient->id, $event->userIds, true));
            $this->assertCount(1, $own);
            $this->assertNotSame((int) $broadcastId, $own->first()->payload['conversationId']);
            $this->assertSame('Sale today', $own->first()->payload['message']['text']);
            $this->assertSame(1, $own->first()->payload['sequence']);
        }

        $this->assertNotContains($blocked->id, $this->recipients($events));

        $onList = $events->filter(fn (MessageCreated $event) => $event->payload['conversationId'] === (int) $broadcastId);
        $this->assertSame([$alice->id], $this->recipients($onList));

        // The private chats carry the usual bookkeeping.
        $this->actingAs($bob)->getJson('/api/conversations')
            ->assertJsonCount(1, 'conversations')
            ->assertJsonPath('conversations.0.unreadCount', 1)
            ->assertJsonPath('conversations.0.preview', 'Sale today');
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
        Conversation::query()->findOrFail($conversationId)->participants()->attach($dave->id);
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

        $events = $this->dispatched(MessageUpdated::class);
        $this->assertSame([$alice->id, $bob->id, $carol->id], $this->recipients($events));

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

    public function test_a_post_deleted_for_everyone_is_never_sent_again(): void
    {
        [$alice, $bob, , $conversationId] = $this->group();
        $messageId = $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", [
            'type' => 'offer',
            'title' => 'Free chair',
        ])->assertCreated()->json('message.id');
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages/{$messageId}/delete", [
            'scope' => 'everyone',
        ])->assertOk();
        $this->fakeChatEvents();

        // The action is refused and changes nothing.
        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/messages/{$messageId}/act", [
            'action' => 'claim',
        ])->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->assertDatabaseCount('message_responses', 0);

        // And even a direct call cannot put the deleted post back on the wire.
        $message = Message::query()->findOrFail($messageId);
        app(ChatRealtime::class)->messageUpdated($message);
        $stale = clone $message;
        $stale->deleted_at = null;
        app(ChatRealtime::class)->messageUpdated($stale);

        Event::assertNotDispatched(MessageUpdated::class);
    }

    public function test_typing_reaches_the_other_members_and_respects_blocks(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->group();
        UserBlock::query()->create(['blocker_user_id' => $carol->id, 'blocked_user_id' => $alice->id]);
        $dmId = $this->actingAs($alice)->postJson('/api/conversations', ['participantUserId' => $bob->id])
            ->json('conversation.id');
        $this->fakeChatEvents();

        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/typing", ['typing' => true])
            ->assertOk();

        $events = $this->dispatched(UserTyping::class);
        $this->assertCount(1, $events);
        // Not the typist, and not the member with a block between them.
        $this->assertSame([$bob->id], $events->first()->userIds);
        $this->assertSame((int) $conversationId, $events->first()->payload['conversationId']);
        $this->assertSame($alice->id, $events->first()->payload['userId']);
        $this->assertTrue($events->first()->payload['typing']);
        $this->assertSame('typing', $events->first()->broadcastAs());

        // In a blocked direct chat nobody is told.
        UserBlock::query()->create(['blocker_user_id' => $bob->id, 'blocked_user_id' => $alice->id]);
        $this->actingAs($alice)->postJson("/api/conversations/{$dmId}/typing", ['typing' => true])->assertOk();
        $this->assertCount(1, $this->dispatched(UserTyping::class));
    }

    public function test_receipts_reach_the_other_members_only_when_something_changed(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->group();
        UserBlock::query()->create(['blocker_user_id' => $carol->id, 'blocked_user_id' => $bob->id]);
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'One']);
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'Two']);
        $this->fakeChatEvents();

        // Fetching marks the messages delivered.
        $this->actingAs($bob)->getJson('/api/conversations')->assertOk();
        $delivered = $this->dispatched(ReceiptUpdated::class);
        $this->assertCount(1, $delivered);
        $this->assertSame([$alice->id], $delivered->first()->userIds);
        $this->assertSame('delivered', $delivered->first()->payload['kind']);
        $this->assertSame($bob->id, $delivered->first()->payload['byUserId']);
        $this->assertSame(2, $delivered->first()->payload['upToSequence']);
        $this->assertSame('receipt', $delivered->first()->broadcastAs());

        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/read")->assertOk();
        $read = $this->dispatched(ReceiptUpdated::class)
            ->filter(fn (ReceiptUpdated $event) => $event->payload['kind'] === 'read');
        $this->assertCount(1, $read);
        $this->assertSame([$alice->id], $read->first()->userIds);
        $this->assertSame(2, $read->first()->payload['upToSequence']);
        // Bob's other devices clear the badge.
        Event::assertDispatched(ConversationUpdated::class, fn (ConversationUpdated $event) => $event->userIds === [$bob->id]
            && $event->payload['reason'] === 'read');

        // Nothing new to mark: no more events.
        $this->actingAs($bob)->getJson('/api/conversations')->assertOk();
        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/read")->assertOk();
        $this->assertCount(2, $this->dispatched(ReceiptUpdated::class));
    }

    public function test_a_realtime_failure_never_fails_the_request(): void
    {
        [$alice, , , $conversationId] = $this->group();
        // Production setting; tests normally rethrow so bugs are not hidden.
        app(ChatRealtime::class)->rethrowFailures = false;
        Event::listen(MessageCreated::class, function () {
            throw new RuntimeException('websocket server is down');
        });

        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'Still sent'])
            ->assertCreated()
            ->assertJsonPath('message.text', 'Still sent');

        $this->assertDatabaseHas('messages', ['conversation_id' => $conversationId, 'body' => 'Still sent']);
    }

    public function test_a_rolled_back_message_sends_no_event(): void
    {
        [$alice, , , $conversationId] = $this->group();
        $this->fakeChatEvents();

        try {
            DB::transaction(function () use ($alice, $conversationId) {
                Message::query()->create([
                    'conversation_id' => $conversationId,
                    'sender_user_id' => $alice->id,
                    'type' => 'text',
                    'body' => 'never happened',
                ]);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertDatabaseMissing('messages', ['body' => 'never happened']);
        Event::assertNotDispatched(MessageCreated::class);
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

    /**
     * @param  class-string<UserChannelEvent>  $event
     */
    private function dispatched(string $event)
    {
        return Event::dispatched($event)->map(fn (array $args) => $args[0])->values();
    }

    /**
     * @return list<int>
     */
    private function recipients($events): array
    {
        return $events->flatMap(fn (UserChannelEvent $event) => $event->userIds)->sort()->values()->all();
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
