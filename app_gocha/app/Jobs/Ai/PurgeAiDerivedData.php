<?php

namespace App\Jobs\Ai;

use App\Services\Ai\Consent\AiDerivedDataPurger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A user turned AI off (4-02, docs/design/ai-consent.md): delete what AI made
 * from their content. Dispatched after the commit by AiConsent::withdraw().
 * Carries the user id only, makes no model call (so it may run on a sync
 * queue) and is safe to run again: every purger deletes what is there and
 * does nothing when nothing is left.
 *
 * It deletes even when the person turned AI back on before it ran: what was
 * made under the withdrawn consent goes, and anything made since is rebuilt.
 */
class PurgeAiDerivedData implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 85;

    public int $backoff = 30;

    public function __construct(public int $userId) {}

    public function handle(): void
    {
        $failed = null;
        foreach ((array) config('gocha.ai.consent.purgers', []) as $class) {
            try {
                $purger = app($class);
                if ($purger instanceof AiDerivedDataPurger) {
                    $purger->purge($this->userId);
                }
            } catch (Throwable $e) {
                // The others still run; the job is retried for this one.
                Log::warning('gocha.ai_consent.purge_failed', [
                    'user_id' => $this->userId,
                    'purger' => class_basename((string) $class),
                    'error' => class_basename($e),
                ]);
                $failed ??= $e;
            }
        }

        if ($failed !== null) {
            throw $failed;
        }

        Log::info('gocha.ai_consent.purged', ['user_id' => $this->userId]);
    }
}
