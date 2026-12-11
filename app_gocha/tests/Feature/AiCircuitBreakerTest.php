<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ai\AiCircuitBreaker;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiCircuitOpenException;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiRefusedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * The OpenAI circuit breaker (4-01, docs/design/ai-pipeline.md section 7):
 * closed -> open -> half-open -> closed, and that it is inert with the flag off.
 */
class AiCircuitBreakerTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    private AiCircuitBreaker $breaker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableAiPipeline(['breaker' => [
            'window_seconds' => 300,
            'min_calls' => 10,
            'failure_percent' => 50,
            'slow_ms' => 12_000,
            'slow_percent' => 60,
            'open_seconds' => 120,
            'max_open_seconds' => 900,
            'probe_seconds' => 60,
        ]]);
        $this->breaker = app(AiCircuitBreaker::class);
    }

    public function test_it_opens_on_the_error_rate_but_not_on_a_few_failures(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->breaker->recordFailure();
        }
        // Nine failures out of nine: still below the minimum number of calls.
        $this->assertSame(AiCircuitBreaker::CLOSED, $this->breaker->status()['state']);
        $this->assertTrue($this->breaker->allow());

        $this->breaker->recordFailure();

        $status = $this->breaker->status();
        $this->assertSame(AiCircuitBreaker::OPEN, $status['state']);
        $this->assertSame(AiCircuitBreaker::REASON_ERROR_RATE, $status['reason']);
        $this->assertFalse($this->breaker->allow());
        $this->assertTrue($this->breaker->blocked());
    }

    public function test_mostly_good_calls_keep_it_closed(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->breaker->recordSuccess(300, 12_000);
        }
        for ($i = 0; $i < 11; $i++) {
            $this->breaker->recordFailure();
        }

        $this->assertSame(AiCircuitBreaker::CLOSED, $this->breaker->status()['state']);

        // Old failures leave the window.
        $this->travel(6)->minutes();
        $this->assertSame(0, $this->breaker->status()['failures']);
    }

    public function test_it_opens_on_latency(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->breaker->recordSuccess(300, 12_000);
        }
        for ($i = 0; $i < 6; $i++) {
            $this->breaker->recordSuccess(15_000, 12_000);
        }

        $status = $this->breaker->status();
        $this->assertSame(AiCircuitBreaker::OPEN, $status['state']);
        $this->assertSame(AiCircuitBreaker::REASON_LATENCY, $status['reason']);
    }

    public function test_a_rejected_key_opens_it_at_once(): void
    {
        $this->breaker->recordFailure(true);

        $this->assertSame(AiCircuitBreaker::REASON_AUTH, $this->breaker->status()['reason']);
        $this->assertFalse($this->breaker->allow());
    }

    public function test_half_open_lets_one_probe_through_and_a_good_probe_closes_it(): void
    {
        $this->trip();
        $this->travel(119)->seconds();
        $this->assertFalse($this->breaker->allow());

        $this->travel(2)->seconds();
        $this->assertSame(AiCircuitBreaker::HALF_OPEN, $this->breaker->status()['state']);
        $this->assertFalse($this->breaker->blocked());
        $this->assertTrue($this->breaker->allow(), 'The first caller is the probe.');
        $this->assertFalse($this->breaker->allow(), 'Only one probe at a time.');

        $this->breaker->recordSuccess(300, 12_000);

        $status = $this->breaker->status();
        $this->assertSame(AiCircuitBreaker::CLOSED, $status['state']);
        // The failures that opened it do not count against the new window.
        $this->assertSame(0, $status['failures']);
        $this->assertTrue($this->breaker->allow());
        $this->breaker->recordFailure();
        $this->assertSame(AiCircuitBreaker::CLOSED, $this->breaker->status()['state']);
    }

    public function test_a_failed_probe_opens_it_again_for_twice_as_long_up_to_the_maximum(): void
    {
        $this->trip();
        $pauses = [];

        for ($i = 0; $i < 5; $i++) {
            $status = $this->breaker->status();
            $pauses[] = $status['retryAt'] - $status['openedAt'];
            $this->travelTo(now()->setTimestamp($status['retryAt'] + 1));
            $this->assertTrue($this->breaker->allow());
            $this->breaker->recordFailure();
            $this->assertSame(AiCircuitBreaker::OPEN, $this->breaker->status()['state']);
        }

        $this->assertSame([120, 240, 480, 900, 900], $pauses);
    }

    public function test_a_call_that_began_before_it_opened_does_not_close_it(): void
    {
        $this->trip();
        $this->breaker->recordSuccess(300, 12_000);

        $this->assertSame(AiCircuitBreaker::OPEN, $this->breaker->status()['state']);
    }

    public function test_reset_closes_it_and_reports_what_it_was(): void
    {
        $this->trip();

        $before = $this->breaker->reset();

        $this->assertSame(AiCircuitBreaker::OPEN, $before['state']);
        $this->assertSame(AiCircuitBreaker::CLOSED, $this->breaker->status()['state']);
        $this->assertTrue($this->breaker->allow());
    }

    public function test_with_the_flag_off_it_never_blocks_or_counts(): void
    {
        $this->trip();
        config(['gocha.ai_pipeline.enabled' => false]);

        $this->assertTrue($this->breaker->allow());
        $this->assertFalse($this->breaker->blocked());

        Http::fake(['https://api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'Hello']]]], 200)]);
        $this->assertSame('Hello', app(MeteredOpenAiClient::class)->chatText([['role' => 'user', 'content' => 'Hi']], 'c', 'test'));
    }

    public function test_the_client_trips_it_on_provider_errors_and_then_sends_nothing(): void
    {
        config(['gocha.ai_pipeline.breaker.min_calls' => 3]);
        Http::fake(['https://api.openai.com/*' => Http::response(['error' => 'down'], 500)]);
        $user = User::factory()->aiEnabled()->create();
        $gate = app(AiGate::class);
        $client = app(MeteredOpenAiClient::class);
        $prompt = [['role' => 'user', 'content' => 'x']];
        $call = fn ($reservation) => $client->chatJsonFor($reservation, $prompt, 'test');

        for ($i = 0; $i < 3; $i++) {
            try {
                $gate->run(AiFeature::CATCH_UP, $user, $call, promptBytes: AiGate::promptBytes($prompt));
                $this->fail('A 500 must fail the call.');
            } catch (RuntimeException $e) {
                $this->assertNotInstanceOf(AiRefusedException::class, $e);
            }
        }
        Http::assertSentCount(3);
        $this->assertSame(AiCircuitBreaker::OPEN, $this->breaker->status()['state']);

        // Open: the gate refuses before any budget is taken or request sent.
        try {
            $gate->run(AiFeature::CATCH_UP, $user, $call, promptBytes: AiGate::promptBytes($prompt));
            $this->fail('The open breaker must refuse.');
        } catch (AiRefusedException $e) {
            $this->assertSame(AiRefusedException::BREAKER_OPEN, $e->reason);
            $this->assertTrue($e->stopsEveryone());
        }
        Http::assertSentCount(3);
        $this->assertSame(3, \App\Models\AiUsageLedger::query()->count());

        // The older calls (Gocha AI chat, transcription, drafts) stop too.
        $this->expectException(OpenAiCircuitOpenException::class);
        $client->chatText([['role' => 'user', 'content' => 'Hi']], 'c', 'test');
    }

    public function test_a_request_we_built_wrongly_does_not_count_against_the_provider(): void
    {
        config(['gocha.ai_pipeline.breaker.min_calls' => 2]);
        Http::fake(['https://api.openai.com/*' => Http::response(['error' => 'bad request'], 400)]);
        $client = app(MeteredOpenAiClient::class);

        for ($i = 0; $i < 4; $i++) {
            try {
                $client->chatText([['role' => 'user', 'content' => 'Hi']], 'c', 'test');
            } catch (RuntimeException) {
            }
        }

        $status = $this->breaker->status();
        $this->assertSame(AiCircuitBreaker::CLOSED, $status['state']);
        $this->assertSame(0, $status['failures']);
    }

    public function test_a_probe_refused_inside_the_client_gives_the_budget_back(): void
    {
        $this->trip();
        $this->travel(121)->seconds();
        // Another worker holds the probe.
        $this->assertTrue($this->breaker->allow());
        Http::fake();
        $user = User::factory()->aiEnabled()->create();
        $client = app(MeteredOpenAiClient::class);

        try {
            $prompt = [['role' => 'user', 'content' => 'x']];
            app(AiGate::class)->run(AiFeature::CATCH_UP, $user, fn ($r) => $client->chatJsonFor($r, $prompt, 'test'), promptBytes: AiGate::promptBytes($prompt));
            $this->fail('Only one probe may pass.');
        } catch (AiRefusedException $e) {
            $this->assertSame(AiRefusedException::BREAKER_OPEN, $e->reason);
        }

        Http::assertNothingSent();
        $this->assertDatabaseHas('ai_usage_ledger', ['status' => 'released', 'cost_micros' => 0]);
        $this->assertDatabaseHas('ai_budget_counters', ['scope' => 'user:'.$user->id, 'spent_micros' => 0, 'calls' => 0]);
    }

    private function trip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->breaker->recordFailure();
        }
        $this->assertSame(AiCircuitBreaker::OPEN, $this->breaker->status()['state']);
    }
}
