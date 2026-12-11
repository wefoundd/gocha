<?php

namespace App\Services\WebsiteReader;

use App\Jobs\Business\ReadBusinessWebsite;
use App\Models\BusinessListing;
use App\Models\BusinessWebsiteRead;
use App\Models\User;
use App\Support\WebsiteReadStatus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Starts, runs and stores website reads (3-04, docs/design/website-reader.md).
 * Logs carry the read id and a reason code only: never a URL's content.
 */
class BusinessWebsiteReadService
{
    public function __construct(private readonly WebsiteReader $reader) {}

    public function enabled(): bool
    {
        return (bool) config('gocha.website_reader.enabled', true);
    }

    /**
     * False when the queue would run the read inside the HTTP request
     * (a `sync` queue outside local and testing), as for push and transcription.
     */
    public function canQueue(): bool
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');

        return $this->enabled() && ! ($driver === 'sync' && ! app()->environment('local', 'testing'));
    }

    /**
     * Seconds to wait when a limit is used up, or 0 when a new read may start.
     */
    public function retryAfter(BusinessListing $listing, User $user): int
    {
        $wait = 0;
        foreach ($this->limits($listing, $user) as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, RateLimiter::availableIn($key), 1);
            }
        }

        return $wait;
    }

    /**
     * Records the read and queues the job. $url must already have passed SafeUrl::parse.
     */
    public function start(BusinessListing $listing, User $user, SafeUrl $url): BusinessWebsiteRead
    {
        foreach (array_keys($this->limits($listing, $user)) as $key) {
            RateLimiter::hit($key, 3600);
        }

        $read = BusinessWebsiteRead::query()->create([
            'business_listing_id' => $listing->id,
            'requested_by_user_id' => $user->id,
            'url' => (string) $url,
            'status' => WebsiteReadStatus::QUEUED,
        ]);

        // Keep only the newest few reads of this business.
        $keepFrom = BusinessWebsiteRead::query()
            ->where('business_listing_id', $listing->id)
            ->orderByDesc('id')
            ->skip(max(1, (int) config('gocha.website_reader.keep_reads', 5)) - 1)
            ->value('id');
        if ($keepFrom !== null) {
            BusinessWebsiteRead::query()
                ->where('business_listing_id', $listing->id)
                ->where('id', '<', $keepFrom)
                ->delete();
        }

        ReadBusinessWebsite::dispatch((int) $read->id)->afterCommit();

        return $read;
    }

    public function activeFor(BusinessListing $listing): ?BusinessWebsiteRead
    {
        $read = BusinessWebsiteRead::query()
            ->where('business_listing_id', $listing->id)
            ->whereIn('status', WebsiteReadStatus::active())
            ->orderByDesc('id')
            ->first();

        return $read !== null && $this->expireIfStale($read)->isActive() ? $read : null;
    }

    /**
     * A read left queued or running (no worker, or a killed worker) is
     * reported as failed instead of spinning forever.
     */
    public function expireIfStale(BusinessWebsiteRead $read): BusinessWebsiteRead
    {
        $staleAfter = (int) config('gocha.website_reader.stale_after_seconds', 600);
        if ($read->isActive() && $read->created_at !== null && $read->created_at->lt(now()->subSeconds($staleAfter))) {
            $this->markFailed((int) $read->id, WebsiteReadException::TIMEOUT);
            $read->refresh();
        }

        return $read;
    }

    public function run(int $readId): void
    {
        // Claim the row: only one worker ever reads a given site for a given read.
        $claimed = BusinessWebsiteRead::query()
            ->whereKey($readId)
            ->where('status', WebsiteReadStatus::QUEUED)
            ->update(['status' => WebsiteReadStatus::RUNNING, 'started_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $read = BusinessWebsiteRead::query()->find($readId);
        if ($read === null) {
            return;
        }

        if (! $this->enabled()) {
            $this->markFailed($readId, 'disabled');

            return;
        }

        try {
            $result = $this->reader->read((string) $read->url);
        } catch (WebsiteReadException $e) {
            $this->markFailed($readId, $e->reason);

            return;
        } catch (Throwable $e) {
            // Class name only: a parser message could quote the page.
            Log::warning('gocha.website_reader.error', ['read_id' => $readId, 'exception' => $e::class]);
            $this->markFailed($readId, WebsiteReadException::INTERNAL);

            return;
        }

        BusinessWebsiteRead::query()
            ->whereKey($readId)
            ->where('status', WebsiteReadStatus::RUNNING)
            ->update([
                'status' => WebsiteReadStatus::DONE,
                'reason' => null,
                'final_url' => $result['finalUrl'],
                'robots_policy' => $result['robotsPolicy'],
                'pages_fetched' => count($result['pages']),
                'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        Log::info('gocha.website_reader.done', ['read_id' => $readId, 'pages' => count($result['pages'])]);
    }

    public function markFailed(int $readId, string $reason): void
    {
        $updated = BusinessWebsiteRead::query()
            ->whereKey($readId)
            ->whereIn('status', WebsiteReadStatus::active())
            ->update([
                'status' => WebsiteReadStatus::FAILED,
                'reason' => substr($reason, 0, 40),
                'result' => null,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated === 1) {
            Log::info('gocha.website_reader.failed', ['read_id' => $readId, 'reason' => $reason]);
        }
    }

    /**
     * @return array<string, int> limiter key => reads per hour
     */
    private function limits(BusinessListing $listing, User $user): array
    {
        $config = (array) config('gocha.website_reader');

        return [
            'website-read:business:'.$listing->id => max(1, (int) $config['per_business_per_hour']),
            'website-read:user:'.$user->id => max(1, (int) $config['per_user_per_hour']),
            'website-read:global' => max(1, (int) $config['global_per_hour']),
        ];
    }
}
