<?php

namespace App\Services\WebsiteReader;

use App\Jobs\Business\ReadBusinessWebsite;
use App\Models\BusinessListing;
use App\Models\BusinessWebsiteRead;
use App\Models\User;
use App\Support\WebsiteReadStatus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use LengthException;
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
        return (bool) config('gocha.website_reader.enabled', false);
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
     * Takes one read from every hourly allowance (business, user, whole
     * service), or none. Returns 0 when the read may start, otherwise the
     * seconds to wait.
     *
     * Atomic: each counter is incremented first and the new value compared,
     * so two requests at the same moment can never both see the last free
     * slot. When any limit is over, the increments of this attempt are taken
     * back, so a refused request uses up nothing: a user who keeps hitting
     * their own limit cannot drain the global allowance.
     */
    public function takeAllowance(BusinessListing $listing, User $user): int
    {
        $taken = [];
        foreach ($this->limits($listing, $user) as $key => $max) {
            $count = RateLimiter::hit($key, 3600);
            $taken[] = $key;
            if ($count > $max) {
                $wait = max(RateLimiter::availableIn($key), 1);
                foreach ($taken as $undo) {
                    RateLimiter::increment($undo, 3600, -1);
                }

                return $wait;
            }
        }

        return 0;
    }

    /**
     * Records the read and queues the job. $url must already have passed
     * SafeUrl::parse, and takeAllowance() must have returned 0.
     */
    public function start(BusinessListing $listing, User $user, SafeUrl $url): BusinessWebsiteRead
    {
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

        try {
            $encoded = $this->encodeResult($result);
            BusinessWebsiteRead::query()
                ->whereKey($readId)
                ->where('status', WebsiteReadStatus::RUNNING)
                ->update([
                    'status' => WebsiteReadStatus::DONE,
                    'reason' => null,
                    'final_url' => $result['finalUrl'],
                    'robots_policy' => $result['robotsPolicy'],
                    'pages_fetched' => count($result['pages']),
                    'result' => $encoded,
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);
        } catch (Throwable $e) {
            // A database error quotes the SQL bindings, which hold the page
            // text. Class name and read id only; the exception goes no further.
            Log::warning('gocha.website_reader.save_failed', ['read_id' => $readId, 'exception' => $e::class]);
            $this->markFailed($readId, WebsiteReadException::SAVE_FAILED);

            return;
        }

        Log::info('gocha.website_reader.done', ['read_id' => $readId, 'pages' => count($result['pages'])]);
    }

    /**
     * The result as stored: JSON, at most `max_result_bytes` (1 MB). When it
     * is over, JSON-LD is dropped page by page (last page first), then page
     * text is cut (last page first), and `truncated` is set on the result
     * and on every page that lost text.
     *
     * @param  array<string, mixed>  $result
     *
     * @throws LengthException when even that is not enough (it cannot be: the rest is capped far below)
     */
    public function encodeResult(array $result): string
    {
        $max = max(1024, (int) config('gocha.website_reader.max_result_bytes', 1024 * 1024));
        $encode = static fn (array $value): string => (string) json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );

        $result['truncated'] = (bool) ($result['truncated'] ?? false);
        $json = $encode($result);
        if (strlen($json) <= $max) {
            return $json;
        }

        $result['truncated'] = true;
        $json = $encode($result);
        $last = count($result['pages'] ?? []) - 1;

        for ($i = $last; $i >= 0 && strlen($json) > $max; $i--) {
            if (($result['pages'][$i]['jsonLd'] ?? []) !== []) {
                $result['pages'][$i]['jsonLd'] = [];
                $json = $encode($result);
            }
        }

        for ($i = $last; $i >= 0 && strlen($json) > $max; $i--) {
            $text = (string) ($result['pages'][$i]['text'] ?? '');
            if ($text === '') {
                continue;
            }
            // Escaping only makes JSON longer than the text, so cutting the
            // excess from the text is always enough for this page's share.
            $keep = max(0, strlen($text) - (strlen($json) - $max));
            $result['pages'][$i]['text'] = mb_strcut($text, 0, $keep, 'UTF-8');
            $result['pages'][$i]['truncated'] = true;
            $json = $encode($result);
        }

        if (strlen($json) > $max) {
            throw new LengthException('website read result over the cap');
        }

        return $json;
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
     * Limiter keys live under `website-read:limit:`. They must not equal the
     * start lock's name (`website-read:business:{id}`, the controller): on a
     * Redis cache both are plain keys, and a counter under the lock's name
     * would keep the lock from ever being taken.
     *
     * @return array<string, int> limiter key => reads per hour
     */
    private function limits(BusinessListing $listing, User $user): array
    {
        $config = (array) config('gocha.website_reader');

        return [
            'website-read:limit:business:'.$listing->id => max(1, (int) $config['per_business_per_hour']),
            'website-read:limit:user:'.$user->id => max(1, (int) $config['per_user_per_hour']),
            'website-read:limit:global' => max(1, (int) $config['global_per_hour']),
        ];
    }
}
