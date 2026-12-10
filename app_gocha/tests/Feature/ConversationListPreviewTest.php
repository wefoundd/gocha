<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
