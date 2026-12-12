<?php

namespace Tests\Feature;

use App\Jobs\Ai\ProcessConversationAi;
use App\Models\AiUsageLedger;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiCallResult;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiPipeline;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Support\MessageType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InteractsWithAiPipeline;
use Tests\Support\TestPrompt;
use Tests\TestCase;

/**
 * The event-driven AI pipeline (4-01, docs/design/ai-pipeline.md): when a job
 * is queued, the single gate, and Catch Up as its first consumer. OpenAI is faked.
 */
class AiPipelineTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    public function test_flag_off_queues_nothing_and_records_nothing(): void
    {
        Queue::fake();
        $this->fakeOpenAiBrief();
        [$alice, $bob] = $this->consentingPair();
        $conversationId = $this->startAiConversation($alice, $bob);

        $this->sendAiText($alice, $conversationId);

        Queue::assertNotPushed(ProcessConversationAi::class);

        // The shipped sweep still works and does not touch the ledger.
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        $this->assertDatabaseCount('catch_up_briefs', 2);
        $this->assertDatabaseCount('ai_usage_ledger', 0);
        $this->assertDatabaseCount('ai_budget_counters', 0);
        Http::assertSent(fn ($request) => array_key_exists('max_tokens', $request->data()));
    }

    public function test_many_messages_in_one_window_queue_one_job(): void
    {
        Queue::fake();
        $this->enableAiPipeline();
        [$alice, $bob] = $this->consentingPair();
        $conversationId = $this->startAiConversation($alice, $bob);

        $this->sendAiText($alice, $conversationId, 'One');
        $this->sendAiText($bob, $conversationId, 'Two');
        $this->sendAiText($alice, $conversationId, 'Three');

        Queue::assertPushed(ProcessConversationAi::class, 1);
        Queue::assertPushed(
            ProcessConversationAi::class,
            fn (ProcessConversationAi $job) => $job->conversationId === $conversationId
                && $job->queue === 'ai'
                && $job->delay !== null,
        );
    }

    public function test_a_new_window_starts_once_the_job_ran_and_other_chats_have_their_own(): void
    {
        Queue::fake();
        $this->enableAiPipeline();
        $this->fakeOpenAiBrief();
        [$alice, $bob] = $this->consentingPair();
        $carol = User::factory()->aiEnabled()->create();
        $first = $this->startAiConversation($alice, $bob);
        $second = $this->startAiConversation($alice, $carol);

        $this->sendAiText($alice, $first);
        $this->sendAiText($alice, $second);
        Queue::assertPushed(ProcessConversationAi::class, 2);

        app(AiPipeline::class)->process($first);
        $this->sendAiText($bob, $first, 'Again');
        $this->sendAiText($carol, $second, 'Still inside the window');

        Queue::assertPushed(ProcessConversationAi::class, 3);
    }

    public function test_a_sender_without_consent_and_non_text_events_queue_nothing(): void
    {
        Queue::fake();
        $this->enableAiPipeline();
        $alice = User::factory()->aiEnabled()->create();
        $declined = User::factory()->create();
        $conversationId = $this->startAiConversation($alice, $declined);

        $this->sendAiText($declined, $conversationId, 'Please keep this away from the model');
        Message::query()->create([
            'conversation_id' => $conversationId,
            'sender_user_id' => $alice->id,
            'type' => MessageType::CALL,
            'body' => '',
        ]);

        Queue::assertNotPushed(ProcessConversationAi::class);
    }

    public function test_a_sync_queue_outside_tests_queues_nothing(): void
    {
        $this->enableAiPipeline();
        Http::fake();
        [$alice, $bob] = $this->consentingPair();
        $conversationId = $this->startAiConversation($alice, $bob);

        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->sendAiText($alice, $conversationId);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }

        // On sync the job would have run inside the request and called OpenAI.
        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_usage_ledger', 0);
    }

    public function test_a_full_queue_sheds_new_work(): void
    {
        Queue::fake();
        $this->enableAiPipeline(['backpressure.hard_depth' => 1]);
        [$alice, $bob] = $this->consentingPair();
        $carol = User::factory()->aiEnabled()->create();
        $first = $this->startAiConversation($alice, $bob);
        $second = $this->startAiConversation($alice, $carol);

        $this->sendAiText($alice, $first);
        $this->sendAiText($alice, $second);

        Queue::assertPushed(ProcessConversationAi::class, 1);
    }

    public function test_the_job_feeds_catch_up_through_the_gate_and_records_the_cost(): void
    {
        $this->enableAiPipeline();
        $this->fakeOpenAiBrief(1000, 100);
        [$alice, $bob] = $this->consentingPair();
        $conversationId = $this->startAiConversation($alice, $bob);

        // The sync test queue runs the job at once.
        $this->sendAiText($alice, $conversationId, 'Dinner on Friday?');

        $this->assertDatabaseCount('catch_up_briefs', 2);
        $this->assertSame(2, AiUsageLedger::query()->where('status', AiUsageLedger::SETTLED)->count());
        // gpt-4o-mini: 1000 input at 150 per 1000 + 100 output at 600 per 1000.
        $this->assertDatabaseHas('ai_usage_ledger', [
            'feature' => AiFeature::CATCH_UP,
            'user_id' => $bob->id,
            'conversation_id' => $conversationId,
            'tier' => 'cheap',
            'model' => 'gpt-4o-mini',
            'input_tokens' => 1000,
            'output_tokens' => 100,
            'cost_micros' => 210,
        ]);
        $this->assertDatabaseHas('ai_budget_counters', ['scope' => 'global', 'period' => now()->utc()->format('Y-m-d'), 'spent_micros' => 420, 'calls' => 2]);
        $this->assertDatabaseHas('ai_budget_counters', ['scope' => 'user:'.$alice->id, 'spent_micros' => 210, 'calls' => 1]);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return ($body['model'] ?? null) === 'gpt-4o-mini'
                && ($body['store'] ?? null) === false
                && ! str_contains((string) json_encode($body), 'test-openai-key');
        });
    }

    public function test_only_consenting_members_get_a_brief_and_only_consented_text_is_sent(): void
    {
        $this->enableAiPipeline();
        $this->fakeOpenAiBrief();
        $alice = User::factory()->aiEnabled()->create();
        $declined = User::factory()->create();
        $conversationId = $this->startAiConversation($alice, $declined);

        $this->sendAiText($declined, $conversationId, 'SECRET-FROM-DECLINED');
        $this->sendAiText($alice, $conversationId, 'Fine by me');

        $this->assertDatabaseCount('catch_up_briefs', 1);
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $alice->id]);
        $this->assertDatabaseMissing('ai_usage_ledger', ['user_id' => $declined->id]);
        Http::assertSent(fn ($request) => ! str_contains((string) json_encode($request->data()), 'SECRET-FROM-DECLINED'));
    }

    public function test_the_gate_refuses_a_user_without_consent_before_anything_is_spent(): void
    {
        $this->enableAiPipeline();
        Http::fake();
        $declined = User::factory()->create();
        $called = false;

        try {
            app(AiGate::class)->run(AiFeature::CATCH_UP, $declined, function () use (&$called) {
                $called = true;

                return new OpenAiCallResult([], 'gpt-4o-mini', 0, 0, 0);
            });
            $this->fail('The gate let a user without consent through.');
        } catch (AiRefusedException $e) {
            $this->assertSame(AiRefusedException::CONSENT, $e->reason);
            $this->assertFalse($e->stopsEveryone());
        }

        $this->assertFalse($called);
        $this->assertDatabaseCount('ai_usage_ledger', 0);
        $this->assertDatabaseCount('ai_budget_counters', 0);
        Http::assertNothingSent();
    }

    public function test_the_gate_refuses_everything_while_the_flag_is_off(): void
    {
        $user = User::factory()->aiEnabled()->create();

        $this->expectException(AiRefusedException::class);
        app(AiGate::class)->run(AiFeature::CATCH_UP, $user, fn () => new OpenAiCallResult([], 'gpt-4o-mini', 0, 0, 0));
    }

    public function test_with_the_flag_on_the_sweep_is_still_the_fallback_and_uses_the_same_budgets(): void
    {
        Queue::fake();
        $this->enableAiPipeline();
        $this->fakeOpenAiBrief();
        [$alice, $bob] = $this->consentingPair();
        $conversationId = $this->startAiConversation($alice, $bob);
        $this->sendAiText($alice, $conversationId);
        $this->assertDatabaseCount('catch_up_briefs', 0);

        // The queued job never ran (no worker): the sweep does the work.
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $this->assertDatabaseCount('catch_up_briefs', 2);
        $this->assertSame(2, AiUsageLedger::query()->where('feature', AiFeature::CATCH_UP)->count());
    }

    public function test_a_users_own_budget_does_not_stop_the_sweep_for_others(): void
    {
        Queue::fake();
        $this->enableAiPipeline(['budgets.user_daily_micros' => AiFeature::estimateMicros(AiFeature::CATCH_UP)]);
        $this->fakeOpenAiBrief();
        [$alice, $bob] = $this->consentingPair();
        $carol = User::factory()->aiEnabled()->create();
        $this->sendAiText($alice, $this->startAiConversation($alice, $bob));
        $this->sendAiText($alice, $this->startAiConversation($alice, $carol));

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        // Alice can afford one brief today; Bob and Carol still get theirs.
        $this->assertSame(1, \App\Models\CatchUpBrief::query()->where('user_id', $alice->id)->count());
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $bob->id]);
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $carol->id]);
    }

    public function test_a_tiered_call_needs_a_reservation_and_uses_its_model(): void
    {
        $this->enableAiPipeline(['features.catch_up.tier' => 'standard', 'tiers.standard' => 'gpt-test-standard']);
        $this->fakeOpenAiBrief(10, 10);
        $user = User::factory()->aiEnabled()->create();

        $prompt = TestPrompt::make('x');
        $result = app(AiGate::class)->run(
            AiFeature::CATCH_UP,
            $user,
            fn ($reservation) => app(MeteredOpenAiClient::class)->chatJsonFor($reservation, $prompt, 'test'),
            promptBytes: AiGate::promptBytes($prompt->messages),
        );

        $this->assertSame('gpt-test-standard', $result->model);
        Http::assertSent(fn ($request) => $request->data()['model'] === 'gpt-test-standard' && ! array_key_exists('temperature', $request->data()));
        // No price configured for that model: the high default price is charged.
        $this->assertDatabaseHas('ai_usage_ledger', ['tier' => 'standard', 'model' => 'gpt-test-standard', 'cost_micros' => 50 + 150]);
    }

    /** @return array{0: User, 1: User} */
    private function consentingPair(): array
    {
        return [User::factory()->aiEnabled()->create(), User::factory()->aiEnabled()->create()];
    }
}
