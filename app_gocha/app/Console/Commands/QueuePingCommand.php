<?php

namespace App\Console\Commands;

use App\Jobs\QueuePing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class QueuePingCommand extends Command
{
    protected $signature = 'gocha:queue-ping {--wait=15 : Seconds to wait for a worker to run the job}';

    protected $description = 'Check that a queue worker is running: dispatch a job and wait for it to write to the cache.';

    public function handle(): int
    {
        $connection = (string) config('queue.default');
        $driver = (string) config('queue.connections.'.$connection.'.driver');

        // On sync the job would run inside this process and prove nothing about a worker.
        // It is also the state in which BROADCAST_DRIVER must not be reverb (docs/design/realtime.md).
        if ($driver === 'sync' || $driver === 'null' || $driver === '') {
            $this->error('queue_ping=fail connection='.$connection.' reason=no_worker_queue');

            return self::FAILURE;
        }

        $token = Str::random(20);
        $started = microtime(true);
        QueuePing::dispatch($token);

        $deadline = $started + max(0, (int) $this->option('wait'));
        do {
            $seen = Cache::get(QueuePing::CACHE_KEY);
            if (is_array($seen) && ($seen['token'] ?? null) === $token) {
                $this->info(sprintf(
                    'queue_ping=ok connection=%s seconds=%.2f at=%s',
                    $connection,
                    microtime(true) - $started,
                    (string) ($seen['at'] ?? ''),
                ));

                return self::SUCCESS;
            }
            usleep(200_000);
        } while (microtime(true) < $deadline);

        $this->error('queue_ping=fail connection='.$connection.' reason=timeout');

        return self::FAILURE;
    }
}
