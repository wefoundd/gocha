<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Models\BusinessWebsiteRead;
use App\Services\WebsiteReader\BusinessWebsiteReadService;
use App\Services\WebsiteReader\SafeUrl;
use App\Services\WebsiteReader\WebsiteReadException;
use App\Support\CorrelationId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Owner-only endpoints of the safe website reader (3-04,
 * docs/design/website-reader.md): start a read, poll it.
 */
class BusinessWebsiteReadController extends Controller
{
    public const LOCK_PREFIX = 'website-read:business:';

    /** Covers the checks and the insert; the job itself runs later on its own queue. */
    private const LOCK_SECONDS = 10;

    public function __construct(private readonly BusinessWebsiteReadService $reads) {}

    public function store(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $validated = $request->validate([
            'url' => ['nullable', 'string', 'max:'.SafeUrl::MAX_LENGTH],
        ]);

        if (! $this->reads->canQueue()) {
            return $this->error(503, 'UNAVAILABLE', 'Reading websites is not available right now.', true);
        }

        $raw = trim((string) ($validated['url'] ?? '')) ?: trim((string) $businessListing->website);
        if ($raw === '') {
            throw ValidationException::withMessages(['url' => ['Enter your website address.']]);
        }
        if (! str_contains($raw, '://')) {
            $raw = 'https://'.$raw;
        }

        try {
            // Syntax rules only (scheme, userinfo, port, host spelling, IP literals).
            // The DNS and address checks run in the job, for every request it makes.
            $url = SafeUrl::parse($raw);
        } catch (WebsiteReadException) {
            throw ValidationException::withMessages([
                'url' => ['Enter the public address of your website, starting with http:// or https://.'],
            ]);
        }

        // The check for a read in progress, the limits and the start run under
        // one short lock per business, so two taps at the same moment cannot
        // both start a read. The loser gets the "in progress" answer.
        $lock = Cache::lock(self::LOCK_PREFIX.$businessListing->id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return $this->inProgress($this->reads->activeFor($businessListing));
        }

        try {
            // One read at a time per business: a second tap returns the one in progress.
            $active = $this->reads->activeFor($businessListing);
            if ($active !== null) {
                return $this->inProgress($active);
            }

            $wait = $this->reads->takeAllowance($businessListing, $request->user());
            if ($wait > 0) {
                return $this->error(429, 'RATE_LIMITED', 'Too many website reads. Try again in '.$wait.' seconds.', true, $wait);
            }

            $read = $this->reads->start($businessListing, $request->user(), $url);
        } finally {
            $lock->release();
        }

        return response()->json(['websiteRead' => $read->fresh()->toOwnerPayload(false)], 202);
    }

    /**
     * 200 with the read in progress. Under lock contention the other request
     * may not have saved its read yet: then `websiteRead` is null and the
     * client polls GET .../website-read for the latest.
     */
    private function inProgress(?BusinessWebsiteRead $active): JsonResponse
    {
        return response()->json(['websiteRead' => $active?->toOwnerPayload(false)], 200);
    }

    public function latest(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $read = BusinessWebsiteRead::query()
            ->where('business_listing_id', $businessListing->id)
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'websiteRead' => $read === null ? null : $this->reads->expireIfStale($read)->toOwnerPayload(),
        ]);
    }

    public function show(Request $request, BusinessListing $businessListing, BusinessWebsiteRead $websiteRead): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        if ((int) $websiteRead->business_listing_id !== (int) $businessListing->id) {
            abort(404);
        }

        return response()->json([
            'websiteRead' => $this->reads->expireIfStale($websiteRead)->toOwnerPayload(),
        ]);
    }

    private function authorizeOwner(Request $request, BusinessListing $listing): void
    {
        if ((int) $listing->owner_user_id !== (int) $request->user()->id) {
            abort(403, 'You can only manage your own business listings.');
        }
    }

    private function error(int $status, string $code, string $message, bool $retryable, ?int $retryAfter = null): JsonResponse
    {
        $body = [
            'code' => $code,
            'message' => $message,
            'correlationId' => CorrelationId::current(),
            'retryable' => $retryable,
            'timestamp' => now()->toIso8601String(),
        ];
        $headers = [];
        if ($retryAfter !== null) {
            $body['retryAfterSeconds'] = $retryAfter;
            $headers['Retry-After'] = (string) $retryAfter;
        }

        return response()->json($body, $status, $headers);
    }
}
