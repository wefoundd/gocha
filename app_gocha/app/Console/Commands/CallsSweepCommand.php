<?php

namespace App\Console\Commands;

use App\Services\Calls\CallService;
use Illuminate\Console\Command;

class CallsSweepCommand extends Command
{
    protected $signature = 'gocha:calls-sweep';

    protected $description = 'End calls that rang past the ring timeout and close calls left open for too long.';

    public function handle(CallService $calls): int
    {
        if (! CallService::enabled()) {
            $this->info('calls_disabled');

            return self::SUCCESS;
        }

        $result = $calls->sweep();
        $this->info('calls_ring_expired='.$result['expired'].' calls_stale_closed='.$result['stale']);

        return self::SUCCESS;
    }
}
