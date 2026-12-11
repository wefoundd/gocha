<?php

namespace App\Jobs\Calls;

use App\Services\Calls\CallService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The reconnect grace after the provider said a participant left: if they
 * did not join again, they leave the call (a 1:1 call ends). Queued with a
 * delay; decides from the database, so running early, late or twice is
 * harmless. gocha:calls-sweep is the fallback.
 */
class EndDroppedParticipant implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $callId, public int $userId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [2, 10];
    }

    public function handle(CallService $calls): void
    {
        if (! CallService::enabled()) {
            $calls->closeDisabled($this->callId);

            return;
        }

        $calls->endDropped($this->callId, $this->userId);
    }
}
