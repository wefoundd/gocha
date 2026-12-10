<?php

namespace Tests\Feature;

use App\Events\Chat\ConversationUpdated;
use App\Events\Chat\MessageCreated;
use App\Events\Chat\ReceiptUpdated;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Privacy and notification settings (1A-11): saved per user, validated, and
 * read receipts enforced by the server.
 */
class AccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_default_to_on_and_need_a_session(): void
    {
        $this->getJson('/api/me/settings')->assertUnauthorized();
        $this->putJson('/api/me/settings', ['privacy' => ['readReceipts' => false]])->assertUnauthorized();

        $user = User::factory()->create(['discoverable' => true]);

        $this->actingAs($user)->getJson('/api/me/settings')
            ->assertOk()
            ->assertExactJson([
                'settings' => [
                    'privacy' => ['readReceipts' => true, 'discoverable' => true],
                    'notifications' => ['messages' => true, 'previews' => true, 'sound' => true],
                ],
            ]);
    }

    public function test_settings_are_saved_per_user_and_a_partial_update_keeps_the_rest(): void
    {
        $alice = User::factory()->create(['discoverable' => true]);
        $bob = User::factory()->create(['discoverable' => true]);

        $this->actingAs($alice)->putJson('/api/me/settings', [
            'privacy' => ['readReceipts' => false],
            'notifications' => ['previews' => false],
        ])
            ->assertOk()
            ->assertJsonPath('settings.privacy.readReceipts', false)
            ->assertJsonPath('settings.privacy.discoverable', true)
            ->assertJsonPath('settings.notifications.messages', true)
            ->assertJsonPath('settings.notifications.previews', false)
            ->assertJsonPath('settings.notifications.sound', true);

        $this->actingAs($alice)->putJson('/api/me/settings', [
            'notifications' => ['sound' => false],
        ])
            ->assertOk()
            ->assertJsonPath('settings.privacy.readReceipts', false)
            ->assertJsonPath('settings.notifications.previews', false)
            ->assertJsonPath('settings.notifications.sound', false);

        $alice->refresh();
        $this->assertFalse($alice->sendsReadReceipts());
        $this->assertSame(['messages' => true, 'previews' => false, 'sound' => false], $alice->notificationPreferences());

        // Bob's settings are untouched.
        $this->actingAs($bob)->getJson('/api/me/settings')
            ->assertOk()
            ->assertJsonPath('settings.privacy.readReceipts', true)
            ->assertJsonPath('settings.notifications.previews', true)
            ->assertJsonPath('settings.notifications.sound', true);
        $this->assertTrue($bob->fresh()->sendsReadReceipts());
    }

    public function test_invalid_settings_are_refused_and_nothing_is_saved(): void
    {
        $user = User::factory()->create();

        $invalid = [
            [],
            ['privacy' => []],
            ['privacy' => ['readReceipts' => 'nope']],
            ['notifications' => ['messages' => 'yes please']],
            ['privacy' => ['lastSeen' => false]],
            ['notifications' => ['vibrate' => false]],
            ['privacy' => 'off'],
            // One bad value refuses the whole request.
            ['privacy' => ['readReceipts' => false], 'notifications' => ['sound' => 'loud']],
        ];

        foreach ($invalid as $body) {
            $this->actingAs($user)->putJson('/api/me/settings', $body)->assertUnprocessable();
        }

        $this->assertTrue($user->fresh()->sendsReadReceipts());
        $this->assertSame(['messages' => true, 'previews' => true, 'sound' => true], $user->fresh()->notificationPreferences());
    }

    public function test_discoverable_from_settings_controls_people_search(): void
    {
        $viewer = User::factory()->create();
        $target = User::factory()->create(['name' => 'Zelda Findme', 'discoverable' => true]);

        $this->actingAs($viewer)->getJson('/api/users/search?q=Zelda')
            ->assertOk()
            ->assertJsonCount(1, 'results');

        $this->actingAs($target)->putJson('/api/me/settings', ['privacy' => ['discoverable' => false]])
            ->assertOk()
            ->assertJsonPath('settings.privacy.discoverable', false);
        // The profile payload the shipped app reads agrees.
        $this->actingAs($target)->getJson('/api/me')->assertJsonPath('user.discoverable', false);

        $this->actingAs($viewer)->getJson('/api/users/search?q=Zelda')
            ->assertOk()
            ->assertJsonCount(0, 'results');
    }

    public function test_with_read_receipts_off_the_sender_only_ever_sees_delivered(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $this->setReadReceipts($bob, false);
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'Hi Bob'])
            ->assertCreated();
        $this->fakeChatEvents();

        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/read")->assertOk();

        // Bob's own unread badge still clears, and his other devices are told.
        $this->actingAs($bob)->getJson("/api/conversations/{$conversationId}")
            ->assertOk()
            ->assertJsonPath('conversation.unreadCount', 0);
        Event::assertDispatched(ConversationUpdated::class, fn (ConversationUpdated $event) => $event->userIds === [$bob->id]
            && $event->payload['reason'] === 'read');

        // Alice is told "delivered", never "read".
        $receipts = $this->dispatched(ReceiptUpdated::class);
        $this->assertCount(1, $receipts);
        $this->assertSame('delivered', $receipts->first()->payload['kind']);
        $this->assertSame([$alice->id], $receipts->first()->userIds);

        $this->assertNull(Message::query()->where('conversation_id', $conversationId)->value('read_at'));
        $this->actingAs($alice)->getJson("/api/conversations/{$conversationId}/messages")
            ->assertOk()
            ->assertJsonPath('messages.0.status', 'delivered');

        // Opening the chat again sends nothing new.
        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/read")->assertOk();
        $this->assertCount(1, $this->dispatched(ReceiptUpdated::class));
        $this->assertCount(1, $this->dispatched(ConversationUpdated::class));
    }

    public function test_someone_with_read_receipts_off_does_not_see_other_peoples(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $this->setReadReceipts($alice, false);
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'Hi Bob'])
            ->assertCreated();
        $this->fakeChatEvents();

        // Bob has receipts on: the message is read, but Alice is not told so.
        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/read")->assertOk();
        $this->assertNotNull(Message::query()->where('conversation_id', $conversationId)->value('read_at'));
        $this->assertCount(0, $this->dispatched(ReceiptUpdated::class)
            ->filter(fn (ReceiptUpdated $event) => $event->payload['kind'] === 'read'));
        $this->actingAs($alice)->getJson("/api/conversations/{$conversationId}/messages")
            ->assertOk()
            ->assertJsonPath('messages.0.status', 'delivered');

        // Turning receipts back on shows it.
        $this->setReadReceipts($alice, true);
        $this->actingAs($alice)->getJson("/api/conversations/{$conversationId}/messages")
            ->assertOk()
            ->assertJsonPath('messages.0.status', 'read');
    }

    public function test_in_a_group_read_receipts_skip_members_who_turned_them_off(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $carol = User::factory()->create();
        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Neighbours',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->json('conversation.id');
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'Hello'])
            ->assertCreated();
        $this->actingAs($carol)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'Hey'])
            ->assertCreated();
        $this->setReadReceipts($carol, false);
        $this->fakeChatEvents();

        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/read")->assertOk();

        $read = $this->dispatched(ReceiptUpdated::class)
            ->filter(fn (ReceiptUpdated $event) => $event->payload['kind'] === 'read');
        $this->assertCount(1, $read);
        $this->assertSame([$alice->id], $read->first()->userIds);
    }

    public function test_the_message_event_status_follows_the_viewer_setting(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $this->setReadReceipts($alice, false);
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'One'])
            ->assertCreated();
        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/read")->assertOk();

        // A later realtime copy of an already-read message: Alice's copy says delivered.
        $this->fakeChatEvents();
        $message = Message::query()->where('conversation_id', $conversationId)->firstOrFail();
        app(\App\Services\Chat\ChatRealtime::class)->messageCreated($message);

        $toAlice = $this->dispatched(MessageCreated::class)
            ->first(fn (MessageCreated $event) => in_array($alice->id, $event->userIds, true));
        $this->assertNotNull($toAlice);
        $this->assertSame('delivered', $toAlice->payload['message']['status']);
    }

    private function setReadReceipts(User $user, bool $enabled): void
    {
        $this->actingAs($user)->putJson('/api/me/settings', ['privacy' => ['readReceipts' => $enabled]])
            ->assertOk()
            ->assertJsonPath('settings.privacy.readReceipts', $enabled);
    }

    /**
     * @return array{0: User, 1: User, 2: int}
     */
    private function directChat(): array
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->assertSuccessful()->json('conversation.id');

        return [$alice, $bob, $conversationId];
    }

    private function fakeChatEvents(): void
    {
        // Only the chat events: faking everything would also switch off model events.
        Event::fake([MessageCreated::class, ConversationUpdated::class, ReceiptUpdated::class]);
    }

    private function dispatched(string $event)
    {
        return Event::dispatched($event)->map(fn (array $args) => $args[0])->values();
    }
}
