<?php

namespace App\Services\Business\Extraction;

use App\Services\Ai\Pipeline\AiConsent;
use App\Exceptions\BusinessPhotoException;
use App\Jobs\Business\ExtractBusinessDraft;
use App\Models\BusinessDraft;
use App\Models\BusinessDraftUpload;
use App\Models\BusinessListing;
use App\Models\BusinessWebsiteRead;
use App\Models\User;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiBudgetExceededException;
use App\Services\Ai\OpenAiCircuitOpenException;
use App\Services\Ai\OpenAiInvalidOutputException;
use App\Services\Business\BusinessPhotoProcessor;
use App\Services\Media\PrivateMedia;
use App\Support\BusinessDraftStatus;
use App\Support\WebsiteReadStatus;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * AI business drafts (3-05, docs/design/business-extraction.md): owner
 * uploads, starting a run, the queued stages, and the stored draft.
 * Approving a draft is BusinessDraftApplier.
 *
 * A run has up to two stages, one OpenAI call each, one queued job each:
 * `website` (text of the latest website read, text model) and `uploads`
 * (menu photos and PDFs, vision model). The validated website half waits in
 * `partial` while the upload half runs; the merged draft lands in `result`.
 *
 * Logs carry ids and reason codes only: never page text, prompts, file
 * contents or model output.
 */
class BusinessDraftService
{
    public const STAGE_WEBSITE = 'website';

    public const STAGE_UPLOADS = 'uploads';

    /** One lock per business for starting a run and for storing an upload. */
    public const LOCK_PREFIX = 'ai-draft:business:';

    public function __construct(
        private readonly MeteredOpenAiClient $openAi,
        private readonly AiConsent $consent,
        private readonly DraftValidator $validator,
        private readonly UploadInspector $inspector,
        private readonly PrivateMedia $media,
        private readonly BusinessPhotoProcessor $images,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('gocha.business_extraction.enabled', false);
    }

    /** False when off, or when the queue would run the job inside the request (sync outside local/testing). */
    public function canQueue(): bool
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');

        return $this->enabled() && ! ($driver === 'sync' && ! app()->environment('local', 'testing'));
    }

    /**
     * The AI consent gate. The website text and menu files are the owner's own
     * content and the draft goes back to the owner, so the rule is the
     * owner's consent (AiConsent::canTrigger), read fresh each time, whoever
     * pressed the button (docs/design/ai-consent.md).
     */
    public function ownerConsents(BusinessListing $listing): bool
    {
        return $this->consent->canTrigger(User::query()->find($listing->owner_user_id), AiConsent::BUSINESS_DRAFT);
    }

    // ---------------------------------------------------------------- uploads

    /**
     * @return Collection<int, BusinessDraftUpload>
     */
    public function uploadsFor(BusinessListing $listing): Collection
    {
        return BusinessDraftUpload::query()
            ->where('business_listing_id', $listing->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Checks the file by its bytes, re-encodes a photo (no metadata), then
     * counts, stores and inserts under the business's lock, so two uploads
     * at once cannot pass the cap together. Consent is checked again after
     * the insert: when the owner turned AI off meanwhile (which purges
     * uploads), the new file and row are removed too.
     *
     * @throws InvalidUploadException
     * @throws UploadLimitException
     * @throws ExtractionException consent withdrawn during the upload
     * @throws LockTimeoutException another upload or start holds the lock
     */
    public function storeUpload(BusinessListing $listing, User $user, UploadedFile $file): BusinessDraftUpload
    {
        $config = (array) config('gocha.business_extraction');
        // Cheap early refusal; the authoritative count is taken under the lock below.
        if (BusinessDraftUpload::query()->where('business_listing_id', $listing->id)->count() >= (int) $config['max_uploads_per_business']) {
            throw new UploadLimitException((int) $config['max_uploads_per_business']);
        }

        $bytes = (string) $file->get();
        $info = $this->inspector->inspect(
            $bytes,
            (int) $config['max_pdf_pages'],
            (int) $config['max_image_pixels'],
            (int) $config['pdf_max_kb'] * 1024,
        );
        if ($info['mime'] !== 'application/pdf') {
            $bytes = $this->stripImage($bytes);
            $info = ['mime' => 'image/jpeg', 'extension' => 'jpg', 'pages' => 1];
        }

        $upload = Cache::lock(self::LOCK_PREFIX.$listing->id, 10)->block(
            max(0, (int) ($config['upload_lock_wait'] ?? 5)),
            function () use ($listing, $user, $bytes, $info, $config) {
                if (BusinessDraftUpload::query()->where('business_listing_id', $listing->id)->count() >= (int) $config['max_uploads_per_business']) {
                    throw new UploadLimitException((int) $config['max_uploads_per_business']);
                }

                $path = BusinessDraftUpload::FOLDER.'/'.$listing->id.'/'.Str::random(40).'.'.$info['extension'];
                $this->media->disk()->put($path, $bytes);

                try {
                    return BusinessDraftUpload::query()->create([
                        'business_listing_id' => $listing->id,
                        'uploaded_by_user_id' => $user->id,
                        'path' => $path,
                        'mime' => $info['mime'],
                        'bytes' => strlen($bytes),
                        'pages' => $info['pages'],
                    ]);
                } catch (Throwable $e) {
                    $this->media->disk()->delete($path);
                    throw $e;
                }
            },
        );

        if (! $this->ownerConsents($listing)) {
            $this->deleteUpload($upload);
            throw new ExtractionException(ExtractionException::CONSENT);
        }

        return $upload;
    }

    /**
     * A menu photo re-encoded by GD (BusinessPhotoProcessor, as for 3-07
     * business photos): EXIF orientation applied, then a fresh JPEG with no
     * EXIF, GPS, XMP or comments, longest side capped.
     *
     * @throws InvalidUploadException
     */
    private function stripImage(string $bytes): string
    {
        $config = (array) config('gocha.business_extraction');
        try {
            return $this->images->process($bytes, [
                'max_pixels' => (int) $config['max_image_pixels'],
                'max_edge' => (int) ($config['image_max_edge'] ?? 2048),
                'min_edge' => 32,
                'jpeg_quality' => (int) ($config['image_jpeg_quality'] ?? 90),
            ])['contents'];
        } catch (BusinessPhotoException $e) {
            throw new InvalidUploadException(($e->extra['reason'] ?? null) === BusinessPhotoProcessor::TOO_LARGE
                ? InvalidUploadException::IMAGE_TOO_LARGE
                : InvalidUploadException::UNREADABLE);
        }
    }

    public function deleteUpload(BusinessDraftUpload $upload): void
    {
        $this->media->disk()->delete($upload->path);
        $upload->delete();
    }

    /**
     * Files of every upload of these listings, for listing and account deletion
     * (the rows go with the database cascade).
     *
     * @param  iterable<int>  $listingIds
     */
    public function deleteUploadFilesFor(iterable $listingIds): void
    {
        $ids = collect($listingIds)->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return;
        }
        $paths = BusinessDraftUpload::query()->whereIn('business_listing_id', $ids)->pluck('path')
            ->filter(fn ($path) => is_string($path) && BusinessDraftUpload::isUploadPath($path))
            ->values()
            ->all();
        if ($paths !== []) {
            $this->media->disk()->delete($paths);
        }
    }

    /**
     * The owner turned AI processing off: every draft and every upload of
     * their listings goes. A job still running finds no row and stops. With
     * `$before` (the withdrawal time), only those made up to then: drafts and
     * uploads from after they turned AI back on stay. Files go before rows.
     */
    public function purgeForOwner(int $userId, ?CarbonInterface $before = null): void
    {
        $listingIds = BusinessListing::query()->where('owner_user_id', $userId)->pluck('id');
        if ($listingIds->isEmpty()) {
            return;
        }
        $made = fn ($query) => $query->whereIn('business_listing_id', $listingIds)
            ->when($before !== null, fn ($inner) => $inner->where('created_at', '<=', $before));

        BusinessDraftUpload::query()->where($made)->orderBy('id')->chunkById(200, function ($uploads) {
            $paths = $uploads->pluck('path')->filter(fn ($path) => is_string($path) && BusinessDraftUpload::isUploadPath($path))->values()->all();
            if ($paths !== []) {
                $this->media->disk()->delete($paths);
            }
            BusinessDraftUpload::query()->whereIn('id', $uploads->pluck('id'))->delete();
        });
        BusinessDraft::query()->where($made)->delete();
    }

    /**
     * Retention: drafts and uploads older than `retention_days`, and files
     * under the upload folder that no row points to (left by a crash) once
     * they are a day old. Files go before rows. Safe to run again.
     *
     * @return array{drafts: int, uploads: int, orphans: int}
     */
    public function prune(): array
    {
        $cutoff = now()->subDays(max(1, (int) config('gocha.business_extraction.retention_days', 30)));
        $disk = $this->media->disk();

        $uploads = 0;
        BusinessDraftUpload::query()->where('created_at', '<', $cutoff)->orderBy('id')
            ->chunkById(200, function ($chunk) use ($disk, &$uploads) {
                $paths = $chunk->pluck('path')->filter(fn ($path) => is_string($path) && BusinessDraftUpload::isUploadPath($path))->values()->all();
                if ($paths !== []) {
                    $disk->delete($paths);
                }
                $uploads += BusinessDraftUpload::query()->whereIn('id', $chunk->pluck('id'))->delete();
            });

        $drafts = BusinessDraft::query()->where('created_at', '<', $cutoff)->delete();

        $orphans = 0;
        $known = BusinessDraftUpload::query()->pluck('path')->flip();
        $settled = now()->subDay()->getTimestamp();
        foreach ($disk->allFiles(BusinessDraftUpload::FOLDER) as $path) {
            if (! isset($known[$path]) && BusinessDraftUpload::isUploadPath($path) && $disk->lastModified($path) < $settled) {
                $disk->delete($path);
                $orphans++;
            }
        }

        return ['drafts' => $drafts, 'uploads' => $uploads, 'orphans' => $orphans];
    }

    // ---------------------------------------------------------------- starting

    /** The newest finished website read of the listing, if any. */
    public function latestWebsiteRead(BusinessListing $listing): ?BusinessWebsiteRead
    {
        return BusinessWebsiteRead::query()
            ->where('business_listing_id', $listing->id)
            ->where('status', WebsiteReadStatus::DONE)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Whether these uploads fit in one run. Returns null when they do,
     * otherwise words for the owner.
     *
     * @param  Collection<int, BusinessDraftUpload>  $uploads
     */
    public function runLimitProblem(Collection $uploads): ?string
    {
        $config = (array) config('gocha.business_extraction');
        if ($uploads->count() > (int) $config['max_files_per_run']) {
            return 'Choose at most '.(int) $config['max_files_per_run'].' files for one run.';
        }
        if ((int) $uploads->sum('pages') > (int) $config['max_pages_per_run']) {
            return 'Choose files with at most '.(int) $config['max_pages_per_run'].' pages in all.';
        }
        if ((int) $uploads->sum('bytes') > (int) $config['max_bytes_per_run']) {
            return 'These files are too large together. Choose fewer files.';
        }

        return null;
    }

    /**
     * Takes one run from every allowance (business per hour and per day, user
     * per hour, whole service per hour), or none: each counter is incremented
     * first and compared, and when one is over this attempt's increments are
     * taken back, so a refused start uses up nothing. Returns 0 when the run
     * may start, otherwise the seconds to wait.
     */
    public function takeAllowance(BusinessListing $listing, User $user): int
    {
        $taken = [];
        foreach ($this->limits($listing, $user) as $key => [$max, $decay]) {
            $count = RateLimiter::hit($key, $decay);
            $taken[$key] = $decay;
            if ($count > $max) {
                $wait = max(RateLimiter::availableIn($key), 1);
                foreach ($taken as $undo => $undoDecay) {
                    RateLimiter::increment($undo, $undoDecay, -1);
                }

                return $wait;
            }
        }

        return 0;
    }

    /**
     * Records the run and queues its first stage. The caller has checked the
     * owner, consent, the inputs and takeAllowance().
     *
     * @param  Collection<int, BusinessDraftUpload>  $uploads
     */
    public function start(BusinessListing $listing, User $user, ?BusinessWebsiteRead $read, Collection $uploads): BusinessDraft
    {
        $stage = $read !== null ? self::STAGE_WEBSITE : self::STAGE_UPLOADS;
        $draft = BusinessDraft::query()->create([
            'business_listing_id' => $listing->id,
            'requested_by_user_id' => $user->id,
            'website_read_id' => $read?->id,
            'upload_ids' => $uploads->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'status' => BusinessDraftStatus::QUEUED,
            'stage' => $stage,
        ]);

        $keepFrom = BusinessDraft::query()
            ->where('business_listing_id', $listing->id)
            ->orderByDesc('id')
            ->skip(max(1, (int) config('gocha.business_extraction.keep_drafts', 5)) - 1)
            ->value('id');
        if ($keepFrom !== null) {
            BusinessDraft::query()
                ->where('business_listing_id', $listing->id)
                ->where('id', '<', $keepFrom)
                ->delete();
        }

        ExtractBusinessDraft::dispatch((int) $draft->id, $stage)->afterCommit();

        return $draft;
    }

    public function activeFor(BusinessListing $listing): ?BusinessDraft
    {
        $draft = BusinessDraft::query()
            ->where('business_listing_id', $listing->id)
            ->whereIn('status', BusinessDraftStatus::active())
            ->orderByDesc('id')
            ->first();

        return $draft !== null && $this->expireIfStale($draft)->isActive() ? $draft : null;
    }

    public function expireIfStale(BusinessDraft $draft): BusinessDraft
    {
        $staleAfter = (int) config('gocha.business_extraction.stale_after_seconds', 900);
        if ($draft->isActive() && $draft->created_at !== null && $draft->created_at->lt(now()->subSeconds($staleAfter))) {
            $this->markFailed((int) $draft->id, ExtractionException::TIMEOUT);
            $draft->refresh();
        }

        return $draft;
    }

    // ---------------------------------------------------------------- running

    /**
     * Runs one stage of a run (called by the job). Only the worker that
     * claims the stage goes on; any failure ends as a reason code on the row.
     */
    public function runStage(int $draftId, string $stage): void
    {
        if (! in_array($stage, [self::STAGE_WEBSITE, self::STAGE_UPLOADS], true)) {
            return;
        }
        $running = $stage.':run';
        $claimed = BusinessDraft::query()
            ->whereKey($draftId)
            ->where('stage', $stage)
            ->whereIn('status', BusinessDraftStatus::active())
            ->update(['status' => BusinessDraftStatus::RUNNING, 'stage' => $running, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        BusinessDraft::query()->whereKey($draftId)->whereNull('started_at')->update(['started_at' => now()]);

        $draft = BusinessDraft::query()->find($draftId);
        $listing = $draft?->businessListing;
        if ($draft === null || $listing === null) {
            return;
        }

        try {
            if (! $this->enabled()) {
                throw new ExtractionException(ExtractionException::DISABLED);
            }
            // Checked again here: consent may have been withdrawn since the start.
            if (! $this->ownerConsents($listing)) {
                throw new ExtractionException(ExtractionException::CONSENT);
            }

            $part = $stage === self::STAGE_WEBSITE
                ? $this->websitePart($draft, $listing)
                : $this->uploadPart($draft, $listing);
        } catch (ExtractionException $e) {
            $this->markFailed($draftId, $e->reason);

            return;
        } catch (OpenAiBudgetExceededException|OpenAiCircuitOpenException) {
            $this->markFailed($draftId, ExtractionException::BUDGET);

            return;
        } catch (OpenAiInvalidOutputException $e) {
            $this->markFailed($draftId, $e->getMessage() === OpenAiInvalidOutputException::REFUSED
                ? ExtractionException::REFUSED
                : ExtractionException::INVALID_OUTPUT);

            return;
        } catch (Throwable $e) {
            // Class name only: an HTTP or parser message could quote content.
            Log::warning('gocha.business_extraction.error', ['draft_id' => $draftId, 'stage' => $stage, 'exception' => $e::class]);
            $this->markFailed($draftId, ExtractionException::AI_ERROR);

            return;
        }

        $uploadIds = array_values(array_map('intval', (array) ($draft->upload_ids ?? [])));
        if ($stage === self::STAGE_WEBSITE && $uploadIds !== []) {
            $this->savePartialAndContinue($draftId, $part);

            return;
        }

        $website = $stage === self::STAGE_WEBSITE ? $part : (is_array($draft->partial) ? $draft->partial : null);
        $upload = $stage === self::STAGE_UPLOADS ? $part : null;
        $this->finish($draftId, $running, $this->merge($website, $upload));
    }

    /**
     * @return array<string, mixed> validated half (DraftValidator::validate)
     */
    private function websitePart(BusinessDraft $draft, BusinessListing $listing): array
    {
        $read = $draft->website_read_id === null ? null : BusinessWebsiteRead::query()
            ->whereKey($draft->website_read_id)
            ->where('business_listing_id', $listing->id)
            ->where('status', WebsiteReadStatus::DONE)
            ->first();
        if ($read === null || ! is_array($read->result)) {
            throw new ExtractionException(ExtractionException::SOURCE_MISSING);
        }

        $config = (array) config('gocha.business_extraction');
        $messages = ExtractionPrompt::websiteMessages(
            ExtractionPrompt::websiteData($read->result, (int) $config['max_input_chars'])
        );
        $output = $this->openAi->structuredJson(
            $messages,
            DraftSchema::schema(),
            DraftSchema::NAME,
            (string) $config['text_model'],
            'business-draft-'.$draft->id,
            'business-extract-website',
        );

        return $this->validated($output, DraftValidator::SOURCE_WEBSITE);
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadPart(BusinessDraft $draft, BusinessListing $listing): array
    {
        $ids = array_values(array_map('intval', (array) ($draft->upload_ids ?? [])));
        $uploads = BusinessDraftUpload::query()
            ->where('business_listing_id', $listing->id)
            ->whereIn('id', $ids === [] ? [0] : $ids)
            ->orderBy('id')
            ->get();
        if ($uploads->isEmpty() || $this->runLimitProblem($uploads) !== null) {
            throw new ExtractionException(ExtractionException::SOURCE_MISSING);
        }

        $files = [];
        foreach ($uploads as $upload) {
            if (! BusinessDraftUpload::isUploadPath($upload->path) || ! $this->media->disk()->exists($upload->path)) {
                throw new ExtractionException(ExtractionException::SOURCE_MISSING);
            }
            $files[] = ['id' => (int) $upload->id, 'mime' => $upload->mime, 'bytes' => (string) $this->media->disk()->get($upload->path)];
        }

        $config = (array) config('gocha.business_extraction');
        $output = $this->openAi->structuredJson(
            ExtractionPrompt::uploadMessages($files, (string) $config['image_detail']),
            DraftSchema::schema(),
            DraftSchema::NAME,
            (string) $config['vision_model'],
            'business-draft-'.$draft->id,
            'business-extract-uploads',
        );

        return $this->validated($output, DraftValidator::SOURCE_UPLOAD);
    }

    /**
     * An answer that does not match the schema exactly is discarded whole.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function validated(array $output, string $source): array
    {
        if (! DraftSchema::conforms($output)) {
            throw new ExtractionException(ExtractionException::INVALID_OUTPUT);
        }

        return $this->validator->validate($output, $source);
    }

    /**
     * The two halves as one draft. Profile fields: the website's value, else
     * the upload's. Currency: the upload's (the owner chose those files),
     * else the website's; an item whose amounts were converted in another
     * currency loses its price and surcharges (inDraftCurrency). Items:
     * upload items first, then website items with a new name, up to the
     * cap. Every field keeps its source.
     *
     * @param  array<string, mixed>|null  $website
     * @param  array<string, mixed>|null  $upload
     * @return array<string, mixed>
     */
    public function merge(?array $website, ?array $upload): array
    {
        $profile = [];
        foreach (['category', 'description', 'phone', 'email', 'address', 'openingHours'] as $field) {
            $profile[$field] = $website['profile'][$field] ?? $upload['profile'][$field] ?? null;
        }

        $currency = null;
        $currencySource = null;
        if (($upload['currency'] ?? null) !== null) {
            [$currency, $currencySource] = [$upload['currency'], DraftValidator::SOURCE_UPLOAD];
        } elseif (($website['currency'] ?? null) !== null) {
            [$currency, $currencySource] = [$website['currency'], DraftValidator::SOURCE_WEBSITE];
        }

        $items = [];
        $seen = [];
        $max = max(0, (int) config('gocha.business_extraction.max_items', 150));
        foreach ([$upload['items'] ?? [], $website['items'] ?? []] as $list) {
            foreach ($list as $item) {
                $key = mb_strtolower((string) $item['name']).'|'.$item['type'];
                if (isset($seen[$key]) || count($items) >= $max) {
                    continue;
                }
                $seen[$key] = true;
                $item = self::inDraftCurrency($item, $currency);
                $item = ['key' => 'i'.(count($items) + 1)] + $item + ['catalogItemId' => null];
                $items[] = $item;
            }
        }

        return [
            'version' => 1,
            'profile' => $profile,
            'currency' => $currency === null ? null : ['value' => $currency, 'status' => DraftValidator::STATUS, 'source' => $currencySource],
            'items' => $items,
            'dropped' => (int) ($website['dropped'] ?? 0) + (int) ($upload['dropped'] ?? 0),
        ];
    }

    /**
     * An item whose amounts were converted in another currency than the
     * draft's (the other half's, or none while it has surcharges) loses its
     * price and every non-zero surcharge (set to null, so the owner has to
     * type them before approving). A zero surcharge is zero in any currency.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function inDraftCurrency(array $item, ?string $currency): array
    {
        $itemCurrency = $item['currency'] ?? null;
        $hasDeltas = false;
        foreach ((array) ($item['options'] ?? []) as $group) {
            foreach ((array) ($group['values'] ?? []) as $value) {
                if (($value['priceDeltaMinor'] ?? 0) !== 0) {
                    $hasDeltas = true;
                }
            }
        }
        if ($itemCurrency === $currency && ! ($itemCurrency === null && $hasDeltas)) {
            return $item;
        }

        $item['priceMinor'] = null;
        $item['currency'] = null;
        foreach ((array) ($item['options'] ?? []) as $g => $group) {
            foreach ((array) ($group['values'] ?? []) as $v => $value) {
                if (($value['priceDeltaMinor'] ?? 0) !== 0) {
                    $item['options'][$g]['values'][$v]['priceDeltaMinor'] = null;
                }
            }
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $part
     */
    private function savePartialAndContinue(int $draftId, array $part): void
    {
        try {
            $updated = BusinessDraft::query()
                ->whereKey($draftId)
                ->where('status', BusinessDraftStatus::RUNNING)
                ->where('stage', self::STAGE_WEBSITE.':run')
                ->update([
                    'stage' => self::STAGE_UPLOADS,
                    'partial' => json_encode($part, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => now(),
                ]);
        } catch (Throwable $e) {
            // A database error quotes the bindings (the draft). Class name only.
            Log::warning('gocha.business_extraction.save_failed', ['draft_id' => $draftId, 'exception' => $e::class]);
            $this->markFailed($draftId, ExtractionException::SAVE_FAILED);

            return;
        }

        if ($updated === 1) {
            ExtractBusinessDraft::dispatch($draftId, self::STAGE_UPLOADS);
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function finish(int $draftId, string $runningStage, array $result): void
    {
        $empty = $result['items'] === [] && array_filter($result['profile'], fn ($field) => $field !== null) === [];
        if ($empty) {
            $this->markFailed($draftId, ExtractionException::NOTHING_FOUND);

            return;
        }

        try {
            BusinessDraft::query()
                ->whereKey($draftId)
                ->where('status', BusinessDraftStatus::RUNNING)
                ->where('stage', $runningStage)
                ->update([
                    'status' => BusinessDraftStatus::DONE,
                    'stage' => null,
                    'reason' => null,
                    'partial' => null,
                    'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);
        } catch (Throwable $e) {
            Log::warning('gocha.business_extraction.save_failed', ['draft_id' => $draftId, 'exception' => $e::class]);
            $this->markFailed($draftId, ExtractionException::SAVE_FAILED);

            return;
        }

        Log::info('gocha.business_extraction.done', [
            'draft_id' => $draftId,
            'items' => count($result['items']),
            'dropped' => $result['dropped'],
        ]);
    }

    public function markFailed(int $draftId, string $reason): void
    {
        $updated = BusinessDraft::query()
            ->whereKey($draftId)
            ->whereIn('status', BusinessDraftStatus::active())
            ->update([
                'status' => BusinessDraftStatus::FAILED,
                'stage' => null,
                'reason' => substr($reason, 0, 40),
                'partial' => null,
                'result' => null,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated === 1) {
            Log::info('gocha.business_extraction.failed', ['draft_id' => $draftId, 'reason' => $reason]);
        }
    }

    /**
     * Limiter keys live under `ai-draft:limit:`, apart from the start lock's
     * name (`ai-draft:business:{id}`), as for the website reader.
     *
     * @return array<string, array{0: int, 1: int}> key => [max, decay seconds]
     */
    private function limits(BusinessListing $listing, User $user): array
    {
        $config = (array) config('gocha.business_extraction');

        return [
            'ai-draft:limit:business-hour:'.$listing->id => [max(1, (int) $config['per_business_per_hour']), 3600],
            'ai-draft:limit:business-day:'.$listing->id => [max(1, (int) $config['per_business_per_day']), 86400],
            'ai-draft:limit:user:'.$user->id => [max(1, (int) $config['per_user_per_hour']), 3600],
            'ai-draft:limit:global' => [max(1, (int) $config['global_per_hour']), 3600],
        ];
    }
}
