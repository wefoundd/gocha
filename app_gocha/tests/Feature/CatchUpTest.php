<?php

namespace Tests\Feature;

use App\Models\CatchUpBrief;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatchUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_writes_viewer_briefs_from_messages_and_get_returns_only_viewer_data(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response($this->openaiPayload([
                'summary' => 'Alice asked about Friday dinner.',
                'attention' => ['Reply about Friday dinner'],
                'plans' => [['when' => 'Friday', 'what' => 'dinner']],
                'priority' => 'high',
            ]), 200),
        ]);

        $alice = User::factory()->aiEnabled()->create(['name' => 'Alice Example']);
        $bob = User::factory()->aiEnabled()->create(['name' => 'Bob Example']);
        $conversationId = $this->startConversation($alice, $bob);
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", [
            'text' => 'Are we still on for Friday dinner?',
        ])->assertCreated();

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $this->assertDatabaseCount('catch_up_briefs', 2);
        $this->assertDatabaseHas('pipeline_heartbeats', [
            'lock_domain' => 'catch-up-generate',
        ]);

        $alicePayload = $this->actingAs($alice)->getJson('/api/catch-up')
            ->assertOk()
            ->assertJsonPath('conversations.0.id', $conversationId)
            ->assertJsonPath('conversations.0.name', 'Bob Example')
            ->assertJsonPath('conversations.0.summary', 'Alice asked about Friday dinner.')
            ->assertJsonPath('conversations.0.priority', 'High')
            ->assertJsonPath('attention.0.text', 'Reply about Friday dinner')
            ->json();

        $this->assertStringContainsString('Friday', $alicePayload['conversations'][0]['plans'][0]);

        $this->actingAs($bob)->getJson('/api/catch-up')
            ->assertOk()
            ->assertJsonPath('conversations.0.name', 'Alice Example')
            ->assertJsonMissing(['name' => 'Bob Example']);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->url() === 'https://api.openai.com/v1/chat/completions'
                && ($body['model'] ?? null) === 'gpt-4o-mini'
                && str_contains((string) data_get($body, 'messages.1.content'), 'Are we still on for Friday dinner?')
                && ! str_contains(json_encode($body), 'test-openai-key');
        });
    }

    public function test_empty_conversations_are_skipped(): void
    {
        Http::fake();

        $alice = User::factory()->aiEnabled()->create();
        $bob = User::factory()->aiEnabled()->create();
        $this->startConversation($alice, $bob);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $this->assertDatabaseCount('catch_up_briefs', 0);
        Http::assertNothingSent();

        $this->actingAs($alice)->getJson('/api/catch-up')
            ->assertOk()
            ->assertJsonPath('briefing', '')
            ->assertJsonPath('conversations', [])
            ->assertJsonPath('attention', []);
    }

    public function test_invalid_model_json_is_rejected(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => '{"summary":"ok","extra":true}']],
                ],
            ], 200),
        ]);

        $alice = User::factory()->aiEnabled()->create();
        $bob = User::factory()->aiEnabled()->create();
        $conversationId = $this->startConversation($alice, $bob);
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", [
            'text' => 'Hello',
        ])->assertCreated();

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $this->assertDatabaseCount('catch_up_briefs', 0);
    }

    public function test_job_skips_conversation_when_source_message_is_unchanged(): void
    {
        $alice = User::factory()->aiEnabled()->create();
        $bob = User::factory()->aiEnabled()->create();
        $conversationId = $this->startConversation($alice, $bob);
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", [
            'text' => 'First note',
        ])->assertCreated();

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response($this->openaiPayload([
                'summary' => 'First note recap.',
                'attention' => [],
                'plans' => [],
                'priority' => 'low',
            ]), 200),
        ]);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        Http::assertSentCount(2);

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response($this->openaiPayload([
                'summary' => 'Should not write.',
                'attention' => [],
                'plans' => [],
                'priority' => 'high',
            ]), 200),
        ]);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame('First note recap.', CatchUpBrief::query()->first()->summary);
    }

    public function test_catch_up_requires_auth(): void
    {
        $this->getJson('/api/catch-up')->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function test_broadcast_list_recipients_get_no_brief_of_the_list(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response($this->openaiPayload([
                'summary' => 'A sale was announced.',
                'attention' => [],
                'plans' => [],
                'priority' => 'low',
            ]), 200),
        ]);

        [$owner, $bob, $carol] = User::factory()->aiEnabled()->count(3)->create()->all();
        $list = (int) $this->actingAs($owner)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $this->actingAs($owner)->postJson("/api/conversations/{$list}/messages", ['text' => 'LIST-SALE today'])->assertCreated();

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        // Only the owner has a brief of the list.
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $owner->id, 'conversation_id' => $list]);
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $bob->id, 'conversation_id' => $list]);
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $carol->id, 'conversation_id' => $list]);

        // A recipient brief written before the fix is never shown...
        CatchUpBrief::query()->create([
            'user_id' => $bob->id, 'conversation_id' => $list, 'summary' => 'RECIPIENT-BRIEF of the list',
            'attention' => ['RECIPIENT-ATTENTION'], 'plans' => [], 'priority' => 'high', 'generated_at' => now(),
        ]);
        $payload = $this->actingAs($bob)->getJson('/api/catch-up')->assertOk()->json();
        $this->assertNotContains($list, array_column($payload['conversations'], 'id'));
        $this->assertStringNotContainsString('RECIPIENT-', (string) json_encode($payload));
        // ...the owner still sees theirs...
        $this->assertContains($list, array_column($this->actingAs($owner)->getJson('/api/catch-up')->json('conversations'), 'id'));

        // ...and the migration deletes it, and only it (safe to run twice).
        $migration = require database_path('migrations/2026_12_12_000001_delete_broadcast_recipient_catch_up_briefs.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $bob->id, 'conversation_id' => $list]);
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $owner->id, 'conversation_id' => $list]);
    }

    private function openaiPayload(array $payload): array
    {
        return [
            'choices' => [
                ['message' => ['content' => json_encode($payload)]],
            ],
        ];
    }

    private function startConversation(User $alice, User $bob): int
    {
        return (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');
    }
}
