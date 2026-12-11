<?php

namespace App\Jobs\Calls;

use App\Services\Calls\CallService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Ends the ringing of one call when nobody answered in time. Queued with a
 * delay when the call starts. It carries the call id only and decides from
 * the database when it runs, so running early, late or twice is harmless.
 */
class ExpireCallRing implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $callId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [2, 10];
    }

    public function handle(CallService $calls): void
    {
        // Switched off while it rang: close it now rather than leave it live.
        if (! CallService::enabled()) {
            $calls->closeDisabled($this->callId);

            return;
        }

        $calls->expireRing($this->callId);
    }
}
