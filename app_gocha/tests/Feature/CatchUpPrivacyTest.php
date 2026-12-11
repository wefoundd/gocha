<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageHide;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\Pipeline\AiPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * Catch Up never sends OpenAI a message the reader cannot see: deleted for
 * everyone (the body stays on the row), deleted by the reader for themselves,
 * or from someone blocked in either direction. Holds with the pipeline flag
 * off (the shipped sweep) and on (the event-driven job), since both use the
 * same generator. OpenAI is faked.
 */
class CatchUpPrivacyTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    public function test_the_sweep_leaves_out_what_the_reader_cannot_see(): void
    {
        $this->assertReaderPromptsAreClean(fn () => $this->artisan('gocha:catch-up-generate')->assertSuccessful());
    }

    public function test_the_pipeline_job_leaves_out_what_the_reader_cannot_see(): void
    {
        $this->assertReaderPromptsAreClean(function (int $conversationId) {
            $this->enableAiPipeline();
            app(AiPipeline::class)->process($conversationId);
        });
    }

    /**
     * Alice reads a group with Bob, Carol, Dave and Erin.
     *
     * @param  callable(int): void  $generate
     */
    private function assertReaderPromptsAreClean(callable $generate): void
    {
        Queue::fake();
        $this->fakeOpenAiBrief();
        [$alice, $bob, $carol, $dave, $erin] = User::factory()->aiEnabled()->count(5)->create()->all();
        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Neighbours',
            'participantUserIds' => [$bob->id, $carol->id, $dave->id, $erin->id],
        ])->assertCreated()->json('conversation.id');

        $this->sendAiText($alice, $conversationId, 'ALICE-OWN');
        $this->sendAiText($bob, $conversationId, 'BOB-VISIBLE');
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

        $generate($conversationId);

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
        // Deleted for everyone reaches nobody's prompt.
        Http::assertNotSent(fn (Request $request) => str_contains((string) json_encode($request->data()), 'BOB-DELETED-FOR-EVERYONE'));
    }

    private function say(User $from, int $conversationId, string $text): Message
    {
        $this->sendAiText($from, $conversationId, $text);

        return Message::query()->where('conversation_id', $conversationId)->latest('id')->firstOrFail();
    }
}
