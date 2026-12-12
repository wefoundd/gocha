<?php

namespace Tests\Feature;

use App\Events\Chat\MessageCreated;
use App\Jobs\Ai\ProcessConversationAi;
use App\Models\AiBudgetCounter;
use App\Models\AiUsageLedger;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\AiCircuitBreaker;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiHttpException;
use App\Services\Ai\OpenAiNotSentException;
use App\Services\Ai\Pipeline\AiBudget;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiModelTiers;
use App\Services\Ai\Pipeline\AiPipeline;
use App\Services\Ai\Pipeline\AiReservation;
use App\Services\CatchUp\CatchUpBriefGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Mockery;
use ReflectionClass;
use RuntimeException;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;
use Throwable;

/**
 * The PR #111 review fixes of the AI pipeline (4-01, docs/design/ai-pipeline.md):
 * failures that must not loop or drain budgets, worst-case estimates, the send
 * hook's cost, the breaker's key rule, sealed reservations, stale reservations,
 * the probe slot, ready-only queue depth and the price table. OpenAI is faked.
 */
class AiPipelineHardeningTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    // ---- H1: failures neither re-queue nor repeat ------------------------------------

    public function test_a_run_where_every_brief_fails_queues_no_follow_up(): void
    {
        [$conversationId] = $this->groupWithPendingWork(4, ['job.max_calls' => 2]);
        $this->fakeOpenAiUnusableBrief();
        $pushedBefore = $this->pushedJobs();

        app(AiPipeline::class)->process($conversationId);

        // Two paid attempts (the job's cap), both failed: no progress, so no follow-up.
        Http::assertSentCount(2);
        $this->assertSame($pushedBefore, $this->pushedJobs());
    }

    public function test_a_run_that_wrote_briefs_and_hit_its_cap_queues_a_follow_up(): void
    {
        [$conversationId] = $this->groupWithPendingWork(4, ['job.max_calls' => 2]);
        $this->fakeOpenAiBrief();
        $pushedBefore = $this->pushedJobs();

        app(AiPipeline::class)->process($conversationId);

        Http::assertSentCount(2);
        $this->assertSame($pushedBefore + 1, $this->pushedJobs());
    }

    public function test_a_failed_brief_is_not_tried_again_until_a_newer_message_arrives(): void
    {
        [$conversationId, $members] = $this->groupWithPendingWork(3);
        $this->fakeOpenAiUnusableBrief();
        $pipeline = app(AiPipeline::class);

        $pipeline->process($conversationId);
        Http::assertSentCount(3);

        // Same messages: every brief is cooling down, nothing is sent or spent.
        $pipeline->process($conversationId);
        $this->assertDatabaseCount('catch_up_briefs', 0);
        Http::assertSentCount(3);
        $this->assertSame(3, AiUsageLedger::query()->count());

        // A newer message lifts the cooldown at once.
        $this->sendAiText($members[1], $conversationId, 'Something new');
        $pipeline->process($conversationId);
        Http::assertSentCount(6);

        // So does the end of the cooldown.
        $this->travel(16)->minutes();
        $pipeline->process($conversationId);
        Http::assertSentCount(9);
    }

    public function test_with_the_flag_on_the_sweep_counts_failed_attempts_toward_its_cap(): void
    {
        $this->groupWithPendingWork(4);
        config(['gocha.catch_up.max_calls_per_run' => 2]);
        $this->fakeOpenAiUnusableBrief();

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        Http::assertSentCount(2);
    }

    public function test_with_the_flag_off_the_sweep_still_tries_everyone_as_shipped(): void
    {
        Queue::fake();
        $members = User::factory()->aiEnabled()->count(4)->create();
        $conversationId = $this->createGroup($members->all());
        $this->sendAiText($members[0], $conversationId, 'Hello all');
        config(['gocha.catch_up.max_calls_per_run' => 2]);
        $this->fakeOpenAiUnusableBrief();

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        // Failures do not count toward the cap (the hourly call budget bounds them).
        Http::assertSentCount(4);
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        Http::assertSentCount(8);
    }

    public function test_the_gate_gives_the_estimate_back_for_a_rejected_request_or_one_never_sent(): void
    {
        $this->enableAiPipeline();
        $user = User::factory()->aiEnabled()->create();
        $client = app(MeteredOpenAiClient::class);
        $gate = app(AiGate::class);
        $prompt = [['role' => 'user', 'content' => 'x']];
        $call = fn (AiReservation $r) => $client->chatJsonFor($r, $prompt, 'test');
        $run = function () use ($gate, $user, $call, $prompt) {
            try {
                $gate->run(AiFeature::CATCH_UP, $user, $call, promptBytes: AiGate::promptBytes($prompt));
                $this->fail('The call must fail.');
            } catch (RuntimeException $e) {
                return $e;
            }
        };
        $day = now()->utc()->format('Y-m-d');
        $answer = [404, 'model_not_found'];
        Http::fake(['https://api.openai.com/*' => function () use (&$answer) {
            return Http::response(['error' => ['code' => $answer[1]]], $answer[0]);
        }]);

        // A 404 (wrong model name) is refused before any work and not billed.
        $this->assertInstanceOf(OpenAiHttpException::class, $run());
        $this->assertDatabaseHas('ai_usage_ledger', ['status' => 'released', 'cost_micros' => 0]);
        $this->assertSame(0, $this->spent('user:'.$user->id, $day));

        // Nothing is sent without a key.
        config(['gocha.openai.api_key' => '']);
        $this->assertInstanceOf(OpenAiNotSentException::class, $run());
        $this->assertSame(2, AiUsageLedger::query()->where('status', 'released')->count());
        $this->assertSame(0, $this->spent('user:'.$user->id, $day));
        $this->assertSame(0, (int) AiBudgetCounter::query()->where('scope', 'user:'.$user->id)->value('calls'));

        // A 429 may have been billed: the estimate stays spent.
        config(['gocha.openai.api_key' => 'test-openai-key']);
        $answer = [429, 'rate_limit_exceeded'];
        $run();
        Http::assertSentCount(2);
        $failed = AiUsageLedger::query()->where('status', 'failed')->sole();
        $this->assertSame((int) $failed->estimate_micros, $this->spent('user:'.$user->id, $day));
    }

    // ---- M1: the estimate is a true worst case ---------------------------------------

    public function test_a_large_prompt_reserves_its_worst_case_and_can_never_overshoot(): void
    {
        $this->enableAiPipeline(['features.catch_up.ceiling_percent' => 100]);
        // 40 000 two-byte characters: 80 000 bytes, the size of 20 messages of 4000 characters.
        $prompt = [['role' => 'system', 'content' => 'Summarize.'], ['role' => 'user', 'content' => str_repeat('é', 40_000)]];
        $bytes = AiGate::promptBytes($prompt);
        $budget = app(AiBudget::class);

        $reservation = $budget->reserve(AiFeature::CATCH_UP, 1, null, 'cheap', 'gpt-4o-mini', 'test', $bytes);

        $worst = AiModelTiers::costMicros('gpt-4o-mini', $bytes, AiFeature::maxOutputTokens(AiFeature::CATCH_UP));
        $this->assertGreaterThan(15 * AiFeature::estimateMicros(AiFeature::CATCH_UP), $worst);
        $this->assertGreaterThanOrEqual($worst, $reservation->estimateMicros);

        // Even if every byte were a token and every output token were used, the settle stays inside.
        $cost = $budget->settle($reservation, $bytes, AiFeature::maxOutputTokens(AiFeature::CATCH_UP));
        $this->assertLessThanOrEqual($reservation->estimateMicros, $cost);
    }

    public function test_catch_up_reserves_for_its_real_prompt_and_the_client_refuses_a_bigger_one(): void
    {
        Queue::fake();
        $this->enableAiPipeline(['features.catch_up.ceiling_percent' => 100]);
        [$alice, $bob] = [User::factory()->aiEnabled()->create(), User::factory()->aiEnabled()->create()];
        $conversationId = $this->startAiConversation($alice, $bob);
        for ($i = 0; $i < 20; $i++) {
            Message::query()->create([
                'conversation_id' => $conversationId,
                'sender_user_id' => $i % 2 ? $alice->id : $bob->id,
                'type' => 'text',
                'body' => str_repeat('a', 4000),
            ]);
        }
        // OpenAI reports as many prompt tokens as there were characters: far above the old fixed estimate.
        $this->fakeOpenAiBrief(80_000, 400);

        $participant = ConversationParticipant::query()->where('conversation_id', $conversationId)->where('user_id', $alice->id)->sole();
        $this->assertSame(CatchUpBriefGenerator::WRITTEN, app(CatchUpBriefGenerator::class)->refreshParticipant($participant, 'test'));

        $row = AiUsageLedger::query()->sole();
        $this->assertSame(AiUsageLedger::SETTLED, $row->status);
        $this->assertGreaterThan(10_000, (int) $row->cost_micros);
        $this->assertGreaterThanOrEqual((int) $row->cost_micros, (int) $row->estimate_micros);

        // A prompt bigger than the one reserved for is never sent, and nothing is spent.
        Http::fake();
        $small = [['role' => 'user', 'content' => 'x']];
        try {
            app(AiGate::class)->run(
                AiFeature::CATCH_UP,
                $alice,
                fn (AiReservation $r) => app(MeteredOpenAiClient::class)->chatJsonFor($r, [['role' => 'user', 'content' => str_repeat('b', 500)]], 'test'),
                promptBytes: AiGate::promptBytes($small),
            );
            $this->fail('A prompt over its reservation must be refused.');
        } catch (OpenAiNotSentException) {
        }
        Http::assertNothingSent();
        $this->assertSame(1, AiUsageLedger::query()->where('status', AiUsageLedger::RELEASED)->count());
    }

    // ---- M2: the send hook ------------------------------------------------------------

    public function test_a_broadcast_send_with_the_flag_on_adds_a_fixed_number_of_queries(): void
    {
        Queue::fake();

        foreach ([4, 16] as $recipients) {
            config(['gocha.ai_pipeline.enabled' => false]);
            $pushed = $this->pushedJobs();
            $off = $this->queriesForBroadcastSend($recipients);
            $this->assertSame($pushed, $this->pushedJobs());

            config(['gocha.ai_pipeline.enabled' => true]);
            $on = $this->queriesForBroadcastSend($recipients);

            // A list send is announced twice (the list's own message, then the batch of
            // copies): one type query each, plus one busy-rate query for the copies.
            // Whatever the list size.
            $this->assertLessThanOrEqual(3, $on - $off, "{$recipients} recipients: {$off} queries off, {$on} on");
        }

        // One job per private chat that got a copy; none for the list itself (no consumer).
        Queue::assertPushed(ProcessConversationAi::class, 4 + 16);
    }

    public function test_a_failing_hook_never_reaches_the_sender_or_the_broadcast(): void
    {
        $this->enableAiPipeline();
        Event::fake([MessageCreated::class]);
        [$alice, $bob] = [User::factory()->aiEnabled()->create(), User::factory()->aiEnabled()->create()];
        $conversationId = $this->startAiConversation($alice, $bob);
        // The AI job cannot be queued.
        Queue::swap(new class(app()) extends QueueFake
        {
            public function push($job, $data = '', $queue = null)
            {
                if ($job instanceof ProcessConversationAi) {
                    throw new RuntimeException('queue down');
                }

                return parent::push($job, $data, $queue);
            }
        });
        $pipeline = new AiPipeline;
        $pipeline->rethrowFailures = false;
        $this->app->instance(AiPipeline::class, $pipeline);

        $this->sendAiText($alice, $conversationId, 'Still delivered');

        Event::assertDispatched(MessageCreated::class, fn (MessageCreated $event) => in_array($bob->id, $event->userIds, true));

        // With failures rethrown (tests), the same fault would have surfaced: the guard is what saved the send.
        $pipeline->rethrowFailures = true;
        $this->expectException(RuntimeException::class);
        $pipeline->arm($conversationId);
    }

    // ---- M3: only invalid_api_key opens the breaker at once ---------------------------

    public function test_an_invalid_api_key_opens_the_breaker_at_once_without_leaking_the_key(): void
    {
        $this->enableAiPipeline();
        Http::fake(['https://api.openai.com/*' => Http::response(['error' => [
            'message' => 'Incorrect API key provided: sk-proj-SECRETKEY123. You can find your API key at ...',
            'type' => 'invalid_request_error',
            'code' => 'invalid_api_key',
        ]], 401)]);

        try {
            app(MeteredOpenAiClient::class)->chatText([['role' => 'user', 'content' => 'Hi']], 'c', 'test');
            $this->fail('A rejected key must fail the call.');
        } catch (OpenAiHttpException $e) {
            $this->assertTrue($e->isKeyRejected());
            $this->assertStringNotContainsString('SECRETKEY', $e->getMessage());
        }

        $status = app(AiCircuitBreaker::class)->status();
        $this->assertSame(AiCircuitBreaker::OPEN, $status['state']);
        $this->assertSame(AiCircuitBreaker::REASON_AUTH, $status['reason']);
    }

    public function test_other_401_and_403_answers_count_as_ordinary_failures(): void
    {
        $this->enableAiPipeline(['breaker.min_calls' => 3]);
        $client = app(MeteredOpenAiClient::class);
        $breaker = app(AiCircuitBreaker::class);
        $answer = [500, null];
        Http::fake(['https://api.openai.com/*' => function () use (&$answer) {
            return Http::response(['error' => ['code' => $answer[1]]], $answer[0]);
        }]);
        $fail = function (int $status, ?string $code) use ($client, &$answer) {
            $answer = [$status, $code];
            try {
                $client->chatText([['role' => 'user', 'content' => 'Hi']], 'c', 'test');
            } catch (OpenAiHttpException $e) {
                $this->assertFalse($e->isKeyRejected());
            }
        };

        $fail(403, 'unsupported_country_region_territory');
        $fail(401, null);
        $status = $breaker->status();
        $this->assertSame(AiCircuitBreaker::CLOSED, $status['state']);
        $this->assertSame(2, $status['failures']);

        // They still count toward the error rate.
        $fail(403, 'model_access_denied');
        $status = $breaker->status();
        $this->assertSame(AiCircuitBreaker::OPEN, $status['state']);
        $this->assertSame(AiCircuitBreaker::REASON_ERROR_RATE, $status['reason']);
    }

    // ---- L1: sealed reservations, consent in one class --------------------------------

    public function test_a_reservation_cannot_be_made_by_hand(): void
    {
        $class = new ReflectionClass(AiReservation::class);
        $this->assertTrue($class->getConstructor()->isPrivate());
        $this->assertTrue($class->getMethod('issue')->isPrivate());

        $this->enableAiPipeline();
        $reservation = app(AiBudget::class)->reserve(AiFeature::CATCH_UP, 1, null, 'cheap', 'gpt-4o-mini', 'test');
        try {
            unserialize(serialize($reservation));
            $this->fail('A reservation must not survive serialization.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('cannot be serialized', $e->getMessage());
        }
    }

    public function test_catch_up_asks_ai_consent_for_every_message_it_sends(): void
    {
        Queue::fake();
        [$alice, $bob] = [User::factory()->aiEnabled()->create(), User::factory()->aiEnabled()->create()];
        $conversationId = $this->startAiConversation($alice, $bob);
        $this->sendAiText($bob, $conversationId, 'FROM-BOB');
        $this->sendAiText($alice, $conversationId, 'FROM-ALICE');
        // A stricter rule applies by changing AiConsent alone.
        $this->app->instance(AiConsent::class, new class($bob->id) extends AiConsent
        {
            public function __construct(private int $refusedSenderId) {}

            public function canProcessMessage(Message $message, string $feature): bool
            {
                return (int) $message->sender_user_id !== $this->refusedSenderId && parent::canProcessMessage($message, $feature);
            }
        });
        $this->fakeOpenAiBrief();

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        Http::assertSent(fn ($request) => str_contains((string) json_encode($request->data()), 'FROM-ALICE'));
        Http::assertNotSent(fn ($request) => str_contains((string) json_encode($request->data()), 'FROM-BOB'));
    }

    // ---- L2: reservations nobody settled ----------------------------------------------

    public function test_stale_reservations_are_closed_and_their_estimate_released_once(): void
    {
        // Mid-day UTC: the 16 minutes this test travels must not cross into the next
        // budget day (it failed when CI ran it shortly before midnight).
        $this->travelTo(now()->utc()->setTime(12, 0));
        $this->enableAiPipeline(['features.catch_up.estimate_micros' => 800, 'features.catch_up.ceiling_percent' => 100]);
        $budget = app(AiBudget::class);
        $day = now()->utc()->format('Y-m-d');
        $stale = $budget->reserve(AiFeature::CATCH_UP, 7, null, 'cheap', 'gpt-4o-mini', 'test');
        $settled = $budget->reserve(AiFeature::CATCH_UP, 7, null, 'cheap', 'gpt-4o-mini', 'test');
        $budget->settle($settled, 1000, 100);
        $this->travel(10)->minutes();
        $fresh = $budget->reserve(AiFeature::CATCH_UP, 7, null, 'cheap', 'gpt-4o-mini', 'test');
        $this->travel(6)->minutes();
        $this->assertSame(800 + 210 + 800, $this->spent('user:7', $day));

        $this->artisan('gocha:ai-reservations-expire')->expectsOutput('ai_reservations_expired=1')->assertSuccessful();

        $this->assertDatabaseHas('ai_usage_ledger', ['id' => $stale->ledgerId, 'status' => 'failed', 'cost_micros' => 0]);
        $this->assertDatabaseHas('ai_usage_ledger', ['id' => $settled->ledgerId, 'status' => 'settled', 'cost_micros' => 210]);
        $this->assertDatabaseHas('ai_usage_ledger', ['id' => $fresh->ledgerId, 'status' => 'reserved']);
        foreach (['user:7' => $day, 'feature:catch_up' => $day, 'global' => $day] as $scope => $period) {
            $this->assertSame(210 + 800, $this->spent($scope, $period), $scope);
        }
        $this->assertSame(210 + 800, $this->spent('global', now()->utc()->format('Y-m')));
        $this->assertSame(3, (int) AiBudgetCounter::query()->where('scope', 'user:7')->value('calls'));

        // Idempotent, and a late settle of the closed row changes nothing.
        $this->artisan('gocha:ai-reservations-expire')->expectsOutput('ai_reservations_expired=0');
        $budget->settle($stale, 1000, 100);
        $this->assertSame(210 + 800, $this->spent('user:7', $day));
    }

    // ---- L3: one probe at a time --------------------------------------------------------

    public function test_the_probe_slot_outlives_the_slowest_call_and_is_released_when_it_ends(): void
    {
        $this->enableAiPipeline(['breaker.probe_seconds' => 60]);
        $breaker = app(AiCircuitBreaker::class);
        for ($i = 0; $i < 10; $i++) {
            $breaker->recordFailure();
        }
        $this->travel(121)->seconds();

        $this->assertSame(AiCircuitBreaker::PROBE, $breaker->admit());
        $this->assertGreaterThanOrEqual(3 * (20 + 5), $breaker->probeHoldSeconds());
        // Past the probe period but inside the longest call: still only the one probe.
        $this->travel(65)->seconds();
        $this->assertSame(AiCircuitBreaker::REFUSED, $breaker->admit());

        // A probe that decided nothing (a 400) frees the slot for the next caller.
        $breaker->releaseProbe();
        Http::fake(['https://api.openai.com/*' => Http::response(['error' => ['code' => 'bad']], 400)]);
        try {
            app(MeteredOpenAiClient::class)->chatText([['role' => 'user', 'content' => 'Hi']], 'c', 'test');
        } catch (OpenAiHttpException) {
        }
        Http::assertSentCount(1);
        $this->assertSame(AiCircuitBreaker::PROBE, $breaker->admit());
    }

    // ---- L4: backpressure counts ready jobs only ----------------------------------------

    public function test_queue_depth_on_redis_counts_only_jobs_ready_to_run(): void
    {
        $redis = Mockery::mock(RedisConnection::class);
        $redis->shouldReceive('llen')->with('queues:ai')->andReturn(3);
        $queue = Mockery::mock(RedisQueue::class);
        $queue->shouldReceive('getConnection')->andReturn($redis);
        $queue->shouldReceive('getQueue')->with('ai')->andReturn('queues:ai');
        // size() would add the delayed and the running jobs.
        $queue->shouldNotReceive('size');
        Queue::shouldReceive('connection')->andReturn($queue);

        $this->assertSame(3, app(AiPipeline::class)->queueDepth());
    }

    // ---- L6: prices ----------------------------------------------------------------------

    public function test_a_bad_price_is_never_cheaper_than_the_default_and_never_negative(): void
    {
        config([
            'gocha.ai_pipeline.default_price' => [5_000, 15_000],
            'gocha.ai_pipeline.prices' => [
                'negative' => [-150, 600],
                'text' => ['cheap', 'free'],
                'short' => [150],
                'fine' => [150, 600],
            ],
        ]);

        foreach (['negative', 'text', 'short', 'unknown'] as $model) {
            $this->assertSame(5_000 + 15_000, AiModelTiers::costMicros($model, 1000, 1000), $model);
        }
        $this->assertSame(150 + 600, AiModelTiers::costMicros('fine', 1000, 1000));

        config(['gocha.ai_pipeline.default_price' => [-1, -1]]);
        $this->assertSame(5_000 + 15_000, AiModelTiers::costMicros('negative', 1000, 1000));
        $this->assertGreaterThanOrEqual(0, AiModelTiers::costMicros('negative', -5, -5));
    }

    // ---- helpers --------------------------------------------------------------------------

    /**
     * A group with one new message whose job has not run, on a real (faked) queue,
     * so process() may queue follow-ups.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{0: int, 1: list<User>}
     */
    private function groupWithPendingWork(int $members, array $overrides = []): array
    {
        Queue::fake();
        config(['queue.default' => 'redis']);
        $this->enableAiPipeline($overrides);
        $users = User::factory()->aiEnabled()->count($members)->create()->all();
        $conversationId = $this->createGroup($users);
        $this->sendAiText($users[0], $conversationId, 'Hello all');

        return [$conversationId, $users];
    }

    /** @param  list<User>  $members  the first one creates it */
    private function createGroup(array $members): int
    {
        return (int) $this->actingAs($members[0])->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Team',
            'participantUserIds' => array_map(fn (User $user) => $user->id, array_slice($members, 1)),
        ])->assertCreated()->json('conversation.id');
    }

    private function queriesForBroadcastSend(int $recipients): int
    {
        $owner = User::factory()->aiEnabled()->create();
        $members = User::factory()->aiEnabled()->count($recipients)->create();
        $listId = $this->actingAs($owner)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => $members->pluck('id')->all(),
        ])->json('conversation.id');

        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $before = $count;
        $this->actingAs($owner)->postJson("/api/conversations/{$listId}/messages", ['text' => 'Sale today'])->assertCreated();

        return $count - $before;
    }

    private function pushedJobs(): int
    {
        return Queue::pushed(ProcessConversationAi::class)->count();
    }

    private function fakeOpenAiUnusableBrief(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode(['unexpected' => true])]]],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10],
            ], 200),
        ]);
    }

    private function spent(string $scope, string $period): int
    {
        return (int) AiBudgetCounter::query()->where('scope', $scope)->where('period', $period)->value('spent_micros');
    }
}
