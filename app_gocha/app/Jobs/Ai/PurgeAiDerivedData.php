<?php

namespace App\Jobs\Ai;

use App\Models\User;
use App\Services\Ai\Consent\AiDerivedDataPurger;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A user turned AI off (4-02, docs/design/ai-consent.md): delete what AI made
 * from their content. Dispatched after the commit by AiConsent::withdraw(), and
 * run again by `gocha:ai-consent-purge-retry` while `users.ai_purge_pending_at`
 * is set. Carries the user id and the withdrawal time only, makes no model call
 * and is safe to run again: every purger deletes what is there and does nothing
 * when nothing is left.
 *
 * Only data made up to the withdrawal is deleted. If the person turned AI back
 * on before the job ran (a slow queue, a retry), what was made under the new
 * consent stays. A failure is thrown so the queue retries; the marker is
 * cleared only when every purger finished.
 */
class PurgeAiDerivedData implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 85;

    public int $backoff = 30;

    /**
     * @param  int|null  $withdrawnAt  Unix time of the withdrawal. Null (a job queued
     *                                 before the time was passed): delete everything.
     */
    public function __construct(public int $userId, public ?int $withdrawnAt = null) {}

    public function handle(): void
    {
        $before = $this->withdrawnAt !== null ? CarbonImmutable::createFromTimestamp($this->withdrawnAt) : null;

        $failed = null;
        foreach ((array) config('gocha.ai.consent.purgers', []) as $class) {
            try {
                $purger = app($class);
                if ($purger instanceof AiDerivedDataPurger) {
                    $purger->purge($this->userId, $before);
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

        // Done for this withdrawal. A later withdrawal set a later marker and has its own job.
        User::query()->whereKey($this->userId)
            ->whereNotNull('ai_purge_pending_at')
            ->when($before !== null, fn ($query) => $query->where('ai_purge_pending_at', '<=', $before))
            ->toBase()
            ->update(['ai_purge_pending_at' => null]);

        Log::info('gocha.ai_consent.purged', ['user_id' => $this->userId]);
    }
}
