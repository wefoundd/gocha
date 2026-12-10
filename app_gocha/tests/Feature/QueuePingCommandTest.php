<?php

namespace Tests\Feature;

use App\Jobs\QueuePing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class QueuePingCommandTest extends TestCase
{
    public function test_it_fails_on_the_sync_queue_without_running_the_job(): void
    {
        config(['queue.default' => 'sync']);

        $this->artisan('gocha:queue-ping', ['--wait' => 0])
            ->expectsOutput('queue_ping=fail connection=sync reason=no_worker_queue')
            ->assertFailed();

        $this->assertNull(Cache::get(QueuePing::CACHE_KEY));
    }

    public function test_it_fails_when_no_worker_picks_the_job_up(): void
    {
        config(['queue.default' => 'redis']);
        Queue::fake();

        $this->artisan('gocha:queue-ping', ['--wait' => 0])
            ->expectsOutput('queue_ping=fail connection=redis reason=timeout')
            ->assertFailed();

        Queue::assertPushed(QueuePing::class, 1);
    }

    public function test_it_succeeds_once_a_worker_has_run_the_job(): void
    {
        config(['queue.default' => 'redis']);
        Queue::fake();
        // Stand in for the worker: the job has run by the time the command looks in the cache.
        Cache::shouldReceive('get')->once()->with(QueuePing::CACHE_KEY)->andReturnUsing(function () {
            $token = Queue::pushed(QueuePing::class)->first()->token;

            return ['token' => $token, 'at' => '2026-12-10T00:00:00+00:00'];
        });

        $this->artisan('gocha:queue-ping', ['--wait' => 0])
            ->expectsOutputToContain('queue_ping=ok connection=redis')
            ->assertSuccessful();
    }

    public function test_the_job_writes_its_token_to_the_cache(): void
    {
        (new QueuePing('abc123'))->handle();

        $seen = Cache::get(QueuePing::CACHE_KEY);
        $this->assertSame('abc123', $seen['token']);
        $this->assertNotEmpty($seen['at']);
    }
}
