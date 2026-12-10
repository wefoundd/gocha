<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Health probe for the queue worker (`gocha:queue-ping`). The worker writes the token it was
 * given to the cache; the command that dispatched it waits for that token to appear.
 */
class QueuePing implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const CACHE_KEY = 'gocha:queue-ping';

    public int $tries = 1;

    public int $timeout = 10;

    public function __construct(public readonly string $token)
    {
    }

    public function handle(): void
    {
        Cache::put(self::CACHE_KEY, [
            'token' => $this->token,
            'at' => now()->utc()->toIso8601String(),
        ], now()->addMinutes(10));
    }
}
