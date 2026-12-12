<?php

namespace Tests\Feature;

use App\Models\CatchUpBrief;
use App\Models\Message;
use App\Models\MessageHide;
use App\Models\User;
use App\Models\UserBlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Catch Up never sends OpenAI a message the reader cannot see: deleted for
 * everyone (the body stays on the row), deleted by the reader for themselves,
 * or from someone blocked in either direction. A broadcast list is only
 * open to its owner, so its recipients get no brief of it. OpenAI is faked.
 */
class CatchUpPrivacyTest extends TestCase
{
    use RefreshDatabase;

    /** Alice reads a group with Bob, Carol, Dave and Erin. */
    public function test_catch_up_leaves_out_what_the_reader_cannot_see(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => json_encode([
                        'summary' => 'A quiet chat.',
                        'attention' => [],
                        'plans' => [],
                        'priority' => 'low',
                    ])]],
                ],
            ], 200),
        ]);

        [$alice, $bob, $carol, $dave, $erin] = User::factory()->aiEnabled()->count(5)->create()->all();
        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Neighbours',
            'participantUserIds' => [$bob->id, $carol->id, $dave->id, $erin->id],
        ])->assertCreated()->json('conversation.id');

        $this->say($alice, $conversationId, 'ALICE-OWN');
        $this->say($bob, $conversationId, 'BOB-VISIBLE');
        $deleted = $this->say($bob, $conversationId, 'BOB-DELETED-FOR-EVERYONE');
        $hidden = $this->say($carol, $conversationId, 'CAROL-DELETED-BY-ALICE');
        $this->say($dave, $conversationId, 'DAVE-BLOCKED-BY-ALICE');
        $this->say($erin, $conversationId, 'ERIN-BLOCKED-ALICE');

        $this->actingAs($bob)->postJson("/api/conversations/{$conversationId}/messages/{$deleted->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages/{$hidden->id}/delete", ['scope' => 'me'])->assertSuccessful();
        $this->assertNotNull($deleted->fresh()->deleted_at);
        $this->assertTrue(MessageHide::query()->where('message_id', $hidden->id)->where('user_id', $alice->id)->exists());
        UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $dave->id]);
        UserBlock::query()->create(['blocker_user_id' => $erin->id, 'blocked_user_id' => $alice->id]);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $prompts = collect(Http::recorded())->map(fn (array $pair) => (string) data_get($pair[0]->data(), 'messages.1.content'));
        $alicePrompt = $prompts->first(fn (string $prompt) => str_contains($prompt, 'You: ALICE-OWN'));
        $bobPrompt = $prompts->first(fn (string $prompt) => str_contains($prompt, 'You: BOB-VISIBLE'));
        $this->assertNotNull($alicePrompt, 'Alice got no brief.');
        $this->assertNotNull($bobPrompt, 'Bob got no brief.');

        $this->assertStringContainsString('BOB-VISIBLE', $alicePrompt);
        foreach (['CAROL-DELETED-BY-ALICE', 'DAVE-BLOCKED-BY-ALICE', 'ERIN-BLOCKED-ALICE'] as $unseen) {
            $this->assertStringNotContainsString($unseen, $alicePrompt);
        }
        // Only Alice deleted Carol's message, and the blocks are Alice's: Bob still has them.
        $this->assertStringContainsString('CAROL-DELETED-BY-ALICE', $bobPrompt);
        $this->assertStringContainsString('DAVE-BLOCKED-BY-ALICE', $bobPrompt);
        $this->assertStringContainsString('ERIN-BLOCKED-ALICE', $bobPrompt);
        // Deleted for everyone reaches nobody's prompt.
        Http::assertNotSent(fn (Request $request) => str_contains((string) json_encode($request->data()), 'BOB-DELETED-FOR-EVERYONE'));
    }

    public function test_broadcast_list_recipients_get_no_brief_of_the_list(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => json_encode([
                        'summary' => 'A sale was announced.',
                        'attention' => [],
                        'plans' => [],
                        'priority' => 'low',
                    ])]],
                ],
            ], 200),
        ]);

        [$owner, $bob, $carol] = User::factory()->aiEnabled()->count(3)->create()->all();
        $list = (int) $this->actingAs($owner)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $this->say($owner, $list, 'LIST-SALE today');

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
        $this->assertStringNotContainsString('RECIPIENT-BRIEF', (string) json_encode($payload));
        $this->assertStringNotContainsString('RECIPIENT-ATTENTION', (string) json_encode($payload));
        // ...the owner still sees theirs...
        $this->assertContains($list, array_column($this->actingAs($owner)->getJson('/api/catch-up')->json('conversations'), 'id'));

        // ...and the migration deletes it, and only it (safe to run twice).
        $migration = require database_path('migrations/2026_12_12_000001_delete_broadcast_recipient_catch_up_briefs.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $bob->id, 'conversation_id' => $list]);
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $owner->id, 'conversation_id' => $list]);
    }

    private function say(User $from, int $conversationId, string $text): Message
    {
        $this->actingAs($from)->postJson("/api/conversations/{$conversationId}/messages", [
            'text' => $text,
        ])->assertCreated();

        return Message::query()->where('conversation_id', $conversationId)->latest('id')->firstOrFail();
    }
}
