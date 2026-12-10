<?php

namespace App\Console\Commands;

use App\Services\Auth\DeviceTokenService;
use Illuminate\Console\Command;

class DeviceTokensPruneCommand extends Command
{
    protected $signature = 'gocha:device-tokens-prune';

    protected $description = 'Delete device tokens that were issued as a successor and never used.';

    public function handle(DeviceTokenService $deviceTokens): int
    {
        $removed = $deviceTokens->pruneOrphanedSuccessors();
        $this->info('device_tokens_pruned='.$removed);

        return self::SUCCESS;
    }
}
