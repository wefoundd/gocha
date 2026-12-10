<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConversationListPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_preview_skips_a_message_deleted_for_everyone(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversationId = $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');

        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'First'])
            ->assertCreated();
        $secret = $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/messages", ['text' => 'Oops secret'])
            ->assertCreated()
            ->json('message.id');

        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/messages/{$secret}/delete", [
            'scope' => 'everyone',
        ])->assertOk();

        $this->actingAs($alice)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.preview', 'First');
    }

    public function test_list_query_count_does_not_grow_with_conversations(): void
    {
        $viewer = User::factory()->create();
        $blocked = User::factory()->create();
        $this->actingAs($viewer)->postJson('/api/blocks', ['userId' => $blocked->id])->assertSuccessful();

        $this->seedIncomingChats($viewer, 2);
        $few = $this->countListQueries($viewer);

        $this->seedIncomingChats($viewer, 6);
        $many = $this->countListQueries($viewer);

        $this->assertSame($few, $many, "Conversation list ran {$few} queries for 2 chats and {$many} for 8.");
    }

    private function seedIncomingChats(User $viewer, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $other = User::factory()->create();
            $conversationId = $this->actingAs($viewer)->postJson('/api/conversations', [
                'participantUserId' => $other->id,
            ])->json('conversation.id');
            $this->actingAs($other)->postJson("/api/conversations/{$conversationId}/messages", [
                'text' => "Hello {$i}",
            ])->assertCreated();
        }
    }

    private function countListQueries(User $viewer): int
    {
        // First call marks messages delivered; measure a steady-state reload.
        $this->actingAs($viewer)->getJson('/api/conversations?limit=50')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->getJson('/api/conversations?limit=50')
            ->assertOk()
            ->assertJsonPath('conversations.0.preview', fn ($preview) => str_starts_with((string) $preview, 'Hello'));
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
