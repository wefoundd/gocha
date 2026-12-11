<?php

namespace App\Console\Commands;

use App\Services\Calls\CallService;
use Illuminate\Console\Command;

class CallsSweepCommand extends Command
{
    protected $signature = 'gocha:calls-sweep';

    protected $description = 'End calls that rang past the ring timeout, check live calls against the provider (lost webhooks) and close calls left open for too long; close every live call while calls are off.';

    public function handle(CallService $calls): int
    {
        // Switched off: nothing may stay live and keep users "in a call".
        if (! CallService::enabled()) {
            $this->info('calls_disabled calls_closed='.$calls->closeAllLive());

            return self::SUCCESS;
        }

        $result = $calls->sweep();
        $this->info('calls_ring_expired='.$result['expired'].' calls_stale_closed='.$result['stale'].' calls_dropped_left='.$result['dropped']);
        $this->info('calls_reconciled='.$result['reconciled']);

        return self::SUCCESS;
    }
}
