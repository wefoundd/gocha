<?php

namespace Tests\Feature;

use App\Events\Chat\ConversationUpdated;
use App\Models\ConversationParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Server-side mute, hidden and locked chat flags (1A-09).
 */
class ChatFlagsTest extends TestCase
{
    use RefreshDatabase;

    public function test_flags_belong_to_one_user_and_come_back_with_the_conversation(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();

        // Nothing set: the keys are present and off, for both the list and one row.
        $this->actingAs($alice)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.muted', false)
            ->assertJsonPath('conversations.0.mutedUntil', null)
            ->assertJsonPath('conversations.0.hidden', false)
            ->assertJsonPath('conversations.0.locked', false);

        $this->actingAs($alice)->putJson("/api/conversations/{$conversationId}/preferences", [
            'muted' => true,
            'hidden' => true,
            'locked' => true,
        ])->assertOk()->assertExactJson([
            'preferences' => [
                'conversationId' => $conversationId,
                'muted' => true,
                'mutedUntil' => null,
                'hidden' => true,
                'locked' => true,
            ],
        ]);

        $this->actingAs($alice)->getJson('/api/conversations')
            ->assertJsonPath('conversations.0.muted', true)
            ->assertJsonPath('conversations.0.hidden', true)
            ->assertJsonPath('conversations.0.locked', true);
        $this->actingAs($alice)->getJson("/api/conversations/{$conversationId}")
            ->assertJsonPath('conversation.locked', true);

        // The other member of the same chat is not affected.
        $this->actingAs($bob)->getJson('/api/conversations')
            ->assertJsonPath('conversations.0.muted', false)
            ->assertJsonPath('conversations.0.hidden', false)
            ->assertJsonPath('conversations.0.locked', false);

        // A partial update leaves the other flags alone.
        $this->actingAs($alice)->putJson("/api/conversations/{$conversationId}/preferences", ['hidden' => false])
            ->assertOk()
            ->assertJsonPath('preferences.hidden', false)
            ->assertJsonPath('preferences.muted', true)
            ->assertJsonPath('preferences.locked', true);
    }

    public function test_only_someone_who_can_open_the_conversation_can_set_flags(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->putJson("/api/conversations/{$conversationId}/preferences", ['muted' => true])
            ->assertForbidden();

        // A broadcast list is only open to its owner, not to its recipients.
        $broadcastId = $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => [$bob->id],
        ])->json('conversation.id');
        $this->actingAs($bob)->putJson("/api/conversations/{$broadcastId}/preferences", ['hidden' => true])
            ->assertForbidden();
        $this->actingAs($alice)->putJson("/api/conversations/{$broadcastId}/preferences", ['hidden' => true])
            ->assertOk();

        $this->assertSame(1, ConversationParticipant::query()->where('is_hidden', true)->count());
        $this->assertSame(0, ConversationParticipant::query()->where('is_muted', true)->count());
    }

    public function test_repeating_an_update_changes_nothing_and_tells_the_users_devices_once(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        Event::fake([ConversationUpdated::class]);

        $first = $this->actingAs($alice)->putJson("/api/conversations/{$conversationId}/preferences", ['locked' => true])
            ->assertOk()->json();
        $row = ConversationParticipant::query()->where('user_id', $alice->id)->firstOrFail();
        $stored = $row->getAttributes();

        $second = $this->actingAs($alice)->putJson("/api/conversations/{$conversationId}/preferences", ['locked' => true])
            ->assertOk()->json();

        $this->assertSame($first, $second);
        $this->assertSame($stored, $row->fresh()->getAttributes());

        // One event, on the user's own channel only: the other member never hears of it.
        $events = Event::dispatched(ConversationUpdated::class)->map(fn (array $args) => $args[0])->values();
        $this->assertCount(1, $events);
        $this->assertSame([$alice->id], $events[0]->userIds);
        $this->assertSame(['conversationId' => $conversationId, 'reason' => 'preferences'], $events[0]->payload);
        $this->assertSame(
            ["private-user.{$alice->id}"],
            array_map(fn ($channel) => $channel->name, $events[0]->broadcastOn()),
        );
    }

    public function test_a_timed_mute_ends_by_itself_and_unmuting_clears_it(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        Carbon::setTestNow('2026-12-11 10:00:00');
        $until = now()->addHour();

        $this->actingAs($alice)->putJson("/api/conversations/{$conversationId}/preferences", [
            'muted' => true,
            'mutedUntil' => $until->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('preferences.muted', true)
            ->assertJsonPath('preferences.mutedUntil', $until->toIso8601String());

        $row = ConversationParticipant::query()->where('user_id', $alice->id)->firstOrFail();
        $this->assertTrue($row->isMuted());

        Carbon::setTestNow($until->copy()->addSecond());
        $this->assertFalse($row->fresh()->isMuted());
        $this->actingAs($alice)->getJson('/api/conversations')
            ->assertJsonPath('conversations.0.muted', false)
            ->assertJsonPath('conversations.0.mutedUntil', null);

        Carbon::setTestNow('2026-12-11 10:00:00');
        $this->actingAs($alice)->putJson("/api/conversations/{$conversationId}/preferences", ['muted' => false])
            ->assertOk()
            ->assertJsonPath('preferences.muted', false);
        $this->assertNull($row->fresh()->muted_until);

        Carbon::setTestNow();
    }

    public function test_no_pin_is_accepted_or_stored(): void
    {
        [$alice, , $conversationId] = $this->directChat();

        foreach (['pin', 'lockPin', 'chatLockPin', 'hiddenChatsPin'] as $field) {
            $this->actingAs($alice)->putJson("/api/conversations/{$conversationId}/preferences", [
                'locked' => true,
                $field => '4821',
            ])->assertStatus(422)->assertJsonValidationErrors($field);
        }

        // The whole request is refused, and there is nowhere a PIN could be kept.
        $row = ConversationParticipant::query()->where('user_id', $alice->id)->firstOrFail();
        $this->assertFalse($row->is_locked);
        $this->assertSame(
            ['conversation_id', 'created_at', 'id', 'is_hidden', 'is_locked', 'is_muted', 'last_read_at', 'muted_until', 'unread_count', 'updated_at', 'user_id'],
            collect(Schema::getColumnListing('conversation_participants'))->sort()->values()->all(),
        );
        $this->assertStringNotContainsString('4821', (string) json_encode($row->getAttributes()));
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
        ])->json('conversation.id');

        return [$alice, $bob, $conversationId];
    }
}
