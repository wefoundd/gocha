<?php

namespace App\Console\Commands;

use App\Jobs\Ai\PurgeAiDerivedData;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finishes the deletion of AI-derived data for people who turned AI off and
 * whose purge has not succeeded yet: `users.ai_purge_pending_at` is set
 * (docs/design/ai-consent.md section 6). On the sync queue a purge that failed
 * inside the request is only reported; on a worker queue the job may have
 * used up its tries. Runs the same job inline with the same withdrawal time.
 * Idempotent; makes no model call.
 */
class AiConsentPurgeRetryCommand extends Command
{
    protected $signature = 'gocha:ai-consent-purge-retry';

    protected $description = 'Run the AI consent purge again for users whose purge has not finished.';

    public function handle(): int
    {
        // Leave a just-queued job time to run first.
        $settled = now()->subMinutes(max(0, (int) config('gocha.ai.consent.purge_retry_after_minutes', 5)));
        $limit = max(1, (int) config('gocha.ai.consent.purge_retry_batch', 50));

        $pending = User::query()
            ->whereNotNull('ai_purge_pending_at')
            ->where('ai_purge_pending_at', '<=', $settled)
            ->orderBy('ai_purge_pending_at')
            ->limit($limit)
            ->get(['id', 'ai_purge_pending_at']);

        $done = 0;
        $failed = 0;
        foreach ($pending as $user) {
            try {
                (new PurgeAiDerivedData((int) $user->id, $user->ai_purge_pending_at?->getTimestamp()))->handle();
                $done++;
            } catch (Throwable $e) {
                // The marker stays; the next run tries again.
                $failed++;
                Log::warning('gocha.ai_consent.purge_retry_failed', [
                    'user_id' => (int) $user->id,
                    'error' => class_basename($e),
                ]);
            }
        }

        $this->info("ai_consent_purges_retried={$done} failed={$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
