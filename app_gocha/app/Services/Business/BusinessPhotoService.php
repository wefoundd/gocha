<?php

namespace App\Services\Business;

use App\Exceptions\BusinessPhotoException;
use App\Jobs\Business\ImportBusinessPhoto;
use App\Models\BusinessListing;
use App\Models\BusinessPhoto;
use App\Models\BusinessWebsiteRead;
use App\Models\User;
use App\Services\WebsiteReader\BusinessWebsiteReadService;
use App\Services\WebsiteReader\FetchBudget;
use App\Services\WebsiteReader\SafeFetcher;
use App\Services\WebsiteReader\SafeUrl;
use App\Services\WebsiteReader\WebsiteReadException;
use App\Support\BusinessPhotoStatus;
use App\Support\GoogleHostedImage;
use App\Support\WebsiteReadStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Business photo gallery (3-07, docs/design/business-photos.md): owner
 * upload, import from the owner's website, order, cover, delete.
 *
 * Rules that hold on every path:
 *  - no photo row is created without the owner's rights statement (who, when, which wording);
 *  - every file is re-encoded by BusinessPhotoProcessor (no EXIF/GPS, capped size, JPEG);
 *  - website images are downloaded only through SafeFetcher::fetchImage, in a queued job
 *    on the `website-reader` queue, and never from a Google photo host (redirects included);
 *  - logs carry ids and reason codes only, never a URL or image content.
 */
class BusinessPhotoService
{
    public const FOLDER = 'business-photos';

    public const NO_WEBSITE_READ = 'NO_WEBSITE_IMAGES';

    public function __construct(
        private readonly BusinessPhotoProcessor $processor,
        private readonly SafeFetcher $fetcher,
        private readonly BusinessWebsiteReadService $reads,
    ) {}

    /**
     * The gallery as the owner sees it: ready photos in order, then the ones
     * still importing or failed.
     *
     * @return Collection<int, BusinessPhoto>
     */
    public function ownerPhotos(BusinessListing $listing): Collection
    {
        $this->expireStale($listing);

        return BusinessPhoto::query()
            ->where('business_listing_id', $listing->id)
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [BusinessPhotoStatus::READY])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * The one gate for the rights statement: refuses before anything is
     * read, decoded, fetched or stored.
     *
     * @throws BusinessPhotoException 422 RIGHTS_STATEMENT_REQUIRED
     */
    public function assertRights(bool $confirmed): void
    {
        if ($confirmed !== true) {
            throw new BusinessPhotoException(
                'RIGHTS_STATEMENT_REQUIRED',
                'Confirm that you own these photos or have the right to use them.',
            );
        }
    }

    /**
     * @throws BusinessPhotoException
     */
    public function upload(BusinessListing $listing, User $owner, string $bytes, bool $rightsConfirmed): BusinessPhoto
    {
        $this->assertRights($rightsConfirmed);

        // Decode and re-encode before taking the lock: it is the slow part.
        $image = $this->processor->process($bytes);
        $path = $this->newPath($listing);

        return DB::transaction(function () use ($listing, $owner, $image, $path) {
            $this->lockBusiness($listing);
            $this->assertRoom($listing, 1);

            Storage::disk('public')->put($path, $image['contents']);
            try {
                $photo = BusinessPhoto::query()->create([
                    'business_listing_id' => $listing->id,
                    'status' => BusinessPhotoStatus::READY,
                    'source' => BusinessPhoto::SOURCE_UPLOAD,
                    'path' => $path,
                    'width' => $image['width'],
                    'height' => $image['height'],
                    'bytes' => strlen($image['contents']),
                    'sort_order' => $this->nextSortOrder($listing),
                    ...$this->rightsFields($owner),
                ]);
                $this->coverIfNone($listing, $photo);
            } catch (Throwable $e) {
                Storage::disk('public')->delete($path);
                throw $e;
            }

            return $photo->fresh();
        });
    }

    /**
     * Image candidates from the latest successful website read, each marked
     * whether it may be imported. Untrusted URLs and alt texts.
     *
     * @return array{websiteRead: array<string, mixed>|null, candidates: list<array<string, mixed>>, importAvailable: bool}
     */
    public function websiteCandidates(BusinessListing $listing): array
    {
        $latest = BusinessWebsiteRead::query()
            ->where('business_listing_id', $listing->id)
            ->orderByDesc('id')
            ->first();
        if ($latest !== null) {
            $latest = $this->reads->expireIfStale($latest);
        }

        $imported = BusinessPhoto::query()
            ->where('business_listing_id', $listing->id)
            ->whereIn('status', BusinessPhotoStatus::counted())
            ->whereNotNull('source_url')
            ->pluck('source_url')
            ->flip();

        $candidates = [];
        foreach ($this->candidateImages($listing) as $image) {
            $url = (string) $image['url'];
            $blocked = $this->blockedReason($url);
            $candidates[] = [
                'url' => $url,
                'alt' => is_string($image['alt'] ?? null) ? mb_substr($image['alt'], 0, 200) : null,
                'source' => $image['source'] ?? null,
                'sameSite' => (bool) ($image['sameSite'] ?? false),
                'allowed' => $blocked === null,
                'blockedReason' => $blocked,
                'imported' => isset($imported[$url]),
            ];
        }

        return [
            'websiteRead' => $latest?->toOwnerPayload(false),
            'candidates' => $candidates,
            'importAvailable' => $this->reads->canQueue(),
        ];
    }

    /**
     * Queues the download of website images the owner picked. Every URL must
     * be one of the image candidates of the latest successful read: the
     * server never fetches an address the owner typed in here. Google photo
     * hosts are refused before anything else is decided.
     *
     * @param  list<string>  $urls
     * @return Collection<int, BusinessPhoto> the new pending rows
     *
     * @throws BusinessPhotoException
     */
    public function import(BusinessListing $listing, User $owner, array $urls, bool $rightsConfirmed): Collection
    {
        $this->assertRights($rightsConfirmed);

        $urls = array_values(array_unique(array_map(static fn ($url) => trim((string) $url), $urls)));

        $google = array_values(array_filter($urls, fn (string $url) => $this->isGoogleHosted($url)));
        if ($google !== []) {
            throw new BusinessPhotoException(
                'GOOGLE_PHOTO_NOT_ALLOWED',
                'Photos hosted by Google (Maps, Business Profile) cannot be imported. Upload your own photos instead.',
                422,
                ['urls' => $google],
            );
        }

        $known = [];
        foreach ($this->candidateImages($listing) as $image) {
            $known[(string) $image['url']] = true;
        }
        if ($known === []) {
            throw new BusinessPhotoException(
                self::NO_WEBSITE_READ,
                'Read your website first, then pick photos from it.',
                409,
            );
        }
        $unknown = array_values(array_filter($urls, static fn (string $url) => ! isset($known[$url])));
        if ($unknown !== []) {
            throw new BusinessPhotoException(
                'NOT_A_WEBSITE_IMAGE',
                'Pick photos from the list found on your website.',
                422,
                ['urls' => $unknown],
            );
        }
        foreach ($urls as $url) {
            if ($this->blockedReason($url) !== null) {
                throw new BusinessPhotoException('INVALID_IMAGE_URL', 'One of these images cannot be imported.', 422, ['urls' => [$url]]);
            }
        }

        if (! $this->reads->canQueue()) {
            throw new BusinessPhotoException('UNAVAILABLE', 'Importing from websites is not available right now.', 503);
        }

        return DB::transaction(function () use ($listing, $owner, $urls) {
            $this->lockBusiness($listing);

            // Already in the gallery or on its way: importing it again is a no-op.
            $existing = BusinessPhoto::query()
                ->where('business_listing_id', $listing->id)
                ->whereIn('status', BusinessPhotoStatus::counted())
                ->whereIn('source_url', $urls)
                ->pluck('source_url')
                ->all();
            $new = array_values(array_diff($urls, $existing));
            if ($new === []) {
                return collect();
            }

            $this->assertRoom($listing, count($new));

            $wait = $this->takeImportAllowance($listing, $owner, count($new));
            if ($wait > 0) {
                throw new BusinessPhotoException(
                    'RATE_LIMITED',
                    'Too many photo imports. Try again in '.$wait.' seconds.',
                    429,
                    ['retryAfterSeconds' => $wait],
                );
            }

            $order = $this->nextSortOrder($listing);
            $rows = collect();
            foreach ($new as $url) {
                $photo = BusinessPhoto::query()->create([
                    'business_listing_id' => $listing->id,
                    'status' => BusinessPhotoStatus::PENDING,
                    'source' => BusinessPhoto::SOURCE_WEBSITE,
                    'source_url' => $url,
                    'sort_order' => $order++,
                    ...$this->rightsFields($owner),
                ]);
                ImportBusinessPhoto::dispatch((int) $photo->id)->afterCommit();
                $rows->push($photo);
            }

            return $rows;
        });
    }

    /**
     * The queued download of one picked website image. Claims the row, then
     * fetches through SafeFetcher (image mode, own size cap, Google hosts
     * refused on every hop), re-encodes and stores. Every failure ends as a
     * reason code on the row.
     */
    public function runImport(int $photoId): void
    {
        $claimed = BusinessPhoto::query()
            ->whereKey($photoId)
            ->where('status', BusinessPhotoStatus::PENDING)
            ->update(['status' => BusinessPhotoStatus::IMPORTING, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $photo = BusinessPhoto::query()->find($photoId);
        if ($photo === null) {
            return;
        }

        if (! $this->reads->enabled()) {
            $this->markFailed($photoId, 'disabled');

            return;
        }

        $config = (array) config('gocha.business_photos');
        try {
            $url = SafeUrl::parse((string) $photo->source_url);
            $budget = new FetchBudget(
                1 + (int) config('gocha.website_reader.max_redirects', 3),
                (float) $config['download_deadline'],
            );
            $response = $this->fetcher->fetchImage(
                $url,
                $budget,
                (int) $config['max_download_bytes'],
                static function (SafeUrl $hop): void {
                    // A website image that redirects to a Google photo host is still a Google photo.
                    if (GoogleHostedImage::matches($hop->host)) {
                        throw new WebsiteReadException(GoogleHostedImage::REASON);
                    }
                },
            );
            if (! $response->isSuccess()) {
                throw new WebsiteReadException(WebsiteReadException::HTTP_ERROR);
            }
            if ($response->truncated) {
                $this->markFailed($photoId, BusinessPhotoProcessor::TOO_LARGE);

                return;
            }
            $image = $this->processor->process($response->body);
        } catch (WebsiteReadException $e) {
            $this->markFailed($photoId, $e->reason);

            return;
        } catch (BusinessPhotoException $e) {
            $this->markFailed($photoId, (string) ($e->extra['reason'] ?? strtolower($e->errorCode)));

            return;
        } catch (Throwable $e) {
            // Class name only: messages can quote the URL.
            Log::warning('gocha.business_photos.import_error', ['photo_id' => $photoId, 'exception' => $e::class]);
            $this->markFailed($photoId, WebsiteReadException::INTERNAL);

            return;
        }

        $listing = BusinessListing::query()->find($photo->business_listing_id);
        if ($listing === null) {
            return;
        }
        $path = $this->newPath($listing);
        Storage::disk('public')->put($path, $image['contents']);

        $saved = DB::transaction(function () use ($listing, $photoId, $path, $image) {
            $this->lockBusiness($listing);
            $updated = BusinessPhoto::query()
                ->whereKey($photoId)
                ->where('status', BusinessPhotoStatus::IMPORTING)
                ->update([
                    'status' => BusinessPhotoStatus::READY,
                    'reason' => null,
                    'path' => $path,
                    'width' => $image['width'],
                    'height' => $image['height'],
                    'bytes' => strlen($image['contents']),
                    'updated_at' => now(),
                ]);
            if ($updated === 1) {
                $this->coverIfNone($listing, BusinessPhoto::query()->findOrFail($photoId));
            }

            return $updated === 1;
        });

        if (! $saved) {
            // Deleted (or expired) while downloading: keep no orphan file.
            Storage::disk('public')->delete($path);

            return;
        }

        Log::info('gocha.business_photos.imported', ['photo_id' => $photoId]);
    }

    public function markFailed(int $photoId, string $reason): void
    {
        $updated = BusinessPhoto::query()
            ->whereKey($photoId)
            ->whereIn('status', BusinessPhotoStatus::active())
            ->update([
                'status' => BusinessPhotoStatus::FAILED,
                'reason' => substr($reason, 0, 40),
                'updated_at' => now(),
            ]);

        if ($updated === 1) {
            Log::info('gocha.business_photos.import_failed', ['photo_id' => $photoId, 'reason' => $reason]);
        }
    }

    /**
     * @param  list<int>  $ids  every ready photo of the listing, exactly once, in the new order
     * @return Collection<int, BusinessPhoto>
     */
    public function reorder(BusinessListing $listing, array $ids): Collection
    {
        DB::transaction(function () use ($listing, $ids) {
            $this->lockBusiness($listing);

            $ready = BusinessPhoto::query()
                ->where('business_listing_id', $listing->id)
                ->where('status', BusinessPhotoStatus::READY)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values()
                ->all();
            $given = array_map('intval', $ids);
            $sorted = $given;
            sort($sorted);

            if ($sorted !== $ready) {
                throw new BusinessPhotoException(
                    'PHOTO_ORDER_MISMATCH',
                    'The list must contain every photo exactly once. Reload and try again.',
                );
            }

            foreach ($given as $position => $id) {
                BusinessPhoto::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });

        return $this->ownerPhotos($listing);
    }

    /**
     * @return Collection<int, BusinessPhoto>
     */
    public function setCover(BusinessListing $listing, BusinessPhoto $photo): Collection
    {
        DB::transaction(function () use ($listing, $photo) {
            $this->lockBusiness($listing);
            $fresh = BusinessPhoto::query()->whereKey($photo->id)->first();
            if ($fresh === null || ! $fresh->isReady()) {
                throw new BusinessPhotoException('PHOTO_NOT_READY', 'This photo is not ready yet.', 409);
            }
            BusinessPhoto::query()->where('business_listing_id', $listing->id)->update(['is_cover' => false]);
            $fresh->forceFill(['is_cover' => true])->save();
        });

        return $this->ownerPhotos($listing);
    }

    /**
     * Removes the row and its file. A removed cover hands the cover to the
     * first remaining photo, unless the listing has its own cover upload.
     *
     * @return Collection<int, BusinessPhoto>
     */
    public function delete(BusinessListing $listing, BusinessPhoto $photo): Collection
    {
        $path = DB::transaction(function () use ($listing, $photo) {
            $this->lockBusiness($listing);
            $fresh = BusinessPhoto::query()->whereKey($photo->id)->first();
            if ($fresh === null) {
                return null;
            }
            $path = $fresh->path;
            $wasCover = $fresh->is_cover;
            $fresh->delete();

            if ($wasCover && ! $listing->fresh()?->cover_photo_path) {
                $next = BusinessPhoto::query()
                    ->where('business_listing_id', $listing->id)
                    ->where('status', BusinessPhotoStatus::READY)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->first();
                $next?->forceFill(['is_cover' => true])->save();
            }

            return $path;
        });

        if (is_string($path) && $path !== '') {
            Storage::disk('public')->delete($path);
        }

        return $this->ownerPhotos($listing);
    }

    /** The owner uploaded a single cover the old way: it wins over a gallery cover. */
    public function clearCover(BusinessListing $listing): void
    {
        BusinessPhoto::query()->where('business_listing_id', $listing->id)->update(['is_cover' => false]);
    }

    /**
     * Files of every photo of these listings; the rows go with the database cascade.
     *
     * @param  iterable<int>  $listingIds
     * @return list<string>
     */
    public function photoPathsFor(iterable $listingIds): array
    {
        $ids = collect($listingIds)->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        return BusinessPhoto::query()
            ->whereIn('business_listing_id', $ids)
            ->whereNotNull('path')
            ->pluck('path')
            ->filter(fn ($path) => is_string($path) && $path !== '')
            ->values()
            ->all();
    }

    public function deleteFilesFor(BusinessListing $listing): void
    {
        $paths = $this->photoPathsFor([$listing->id]);
        if ($paths !== []) {
            Storage::disk('public')->delete($paths);
        }
    }

    /**
     * @return array<string, int>
     */
    public function limits(): array
    {
        $config = (array) config('gocha.business_photos');

        return [
            'maxPhotos' => (int) $config['max_photos'],
            'maxUploadBytes' => (int) $config['max_upload_kb'] * 1024,
            'minEdge' => (int) $config['min_edge'],
        ];
    }

    public function isGoogleHosted(string $url): bool
    {
        try {
            return GoogleHostedImage::matches(SafeUrl::parse($url)->host);
        } catch (WebsiteReadException) {
            // Not a URL our parser accepts; still refuse an obvious Google host.
            $host = parse_url($url, PHP_URL_HOST);

            return is_string($host) && GoogleHostedImage::matches($host);
        }
    }

    /** Why a candidate cannot be imported, or null. */
    private function blockedReason(string $url): ?string
    {
        if ($this->isGoogleHosted($url)) {
            return GoogleHostedImage::REASON;
        }
        try {
            SafeUrl::parse($url);
        } catch (WebsiteReadException) {
            return 'invalid_url';
        }

        return null;
    }

    /**
     * Image entries of the latest successful read of this listing's website.
     *
     * @return list<array<string, mixed>>
     */
    private function candidateImages(BusinessListing $listing): array
    {
        $read = BusinessWebsiteRead::query()
            ->where('business_listing_id', $listing->id)
            ->where('status', WebsiteReadStatus::DONE)
            ->orderByDesc('id')
            ->first();
        $images = is_array($read?->result) ? ($read->result['images'] ?? []) : [];

        return array_values(array_filter(
            is_array($images) ? $images : [],
            static fn ($image) => is_array($image) && is_string($image['url'] ?? null) && $image['url'] !== '',
        ));
    }

    /**
     * @throws BusinessPhotoException 422 PHOTO_LIMIT_REACHED
     */
    private function assertRoom(BusinessListing $listing, int $adding): void
    {
        $max = max(1, (int) config('gocha.business_photos.max_photos'));
        $count = BusinessPhoto::query()
            ->where('business_listing_id', $listing->id)
            ->whereIn('status', BusinessPhotoStatus::counted())
            ->count();
        if ($count + $adding > $max) {
            throw new BusinessPhotoException(
                'PHOTO_LIMIT_REACHED',
                'A business can have up to '.$max.' photos. Remove one to add another.',
                422,
                ['maxPhotos' => $max, 'remaining' => max(0, $max - $count)],
            );
        }
    }

    /**
     * Atomic, like website reads: every counter is incremented by $count
     * first and compared; when one is over, this attempt's increments are
     * taken back. Returns 0 or the seconds to wait.
     */
    private function takeImportAllowance(BusinessListing $listing, User $user, int $count): int
    {
        $config = (array) config('gocha.business_photos');
        $limits = [
            'business-photos:import:business:'.$listing->id => max(1, (int) $config['import_per_business_per_hour']),
            'business-photos:import:user:'.$user->id => max(1, (int) $config['import_per_user_per_hour']),
            'business-photos:import:global' => max(1, (int) $config['import_global_per_hour']),
        ];

        $taken = [];
        foreach ($limits as $key => $max) {
            $value = RateLimiter::increment($key, 3600, $count);
            $taken[] = $key;
            if ($value > $max) {
                $wait = max(RateLimiter::availableIn($key), 1);
                foreach ($taken as $undo) {
                    RateLimiter::increment($undo, 3600, -$count);
                }

                return $wait;
            }
        }

        return 0;
    }

    private function expireStale(BusinessListing $listing): void
    {
        $staleAfter = (int) config('gocha.business_photos.stale_after_seconds', 600);
        BusinessPhoto::query()
            ->where('business_listing_id', $listing->id)
            ->whereIn('status', BusinessPhotoStatus::active())
            ->where('updated_at', '<', now()->subSeconds($staleAfter))
            ->pluck('id')
            ->each(fn ($id) => $this->markFailed((int) $id, WebsiteReadException::TIMEOUT));
    }

    private function coverIfNone(BusinessListing $listing, BusinessPhoto $photo): void
    {
        if (! $photo->isReady()) {
            return;
        }
        $hasCover = $listing->cover_photo_path
            || BusinessPhoto::query()
                ->where('business_listing_id', $listing->id)
                ->where('is_cover', true)
                ->exists();
        if (! $hasCover) {
            $photo->forceFill(['is_cover' => true])->save();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rightsFields(User $owner): array
    {
        return [
            'rights_confirmed_by_user_id' => $owner->id,
            'rights_confirmed_at' => now(),
            'rights_statement' => (string) config('gocha.business_photos.rights_statement'),
        ];
    }

    private function nextSortOrder(BusinessListing $listing): int
    {
        return (int) BusinessPhoto::query()->where('business_listing_id', $listing->id)->max('sort_order') + 1;
    }

    private function newPath(BusinessListing $listing): string
    {
        return self::FOLDER.'/'.$listing->id.'/'.Str::random(24).'.jpg';
    }

    private function lockBusiness(BusinessListing $listing): void
    {
        BusinessListing::query()->whereKey($listing->id)->lockForUpdate()->first();
    }
}
