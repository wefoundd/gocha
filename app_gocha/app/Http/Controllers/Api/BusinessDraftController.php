<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessDraft;
use App\Models\BusinessDraftUpload;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Services\Business\Extraction\BusinessDraftApplier;
use App\Services\Business\Extraction\BusinessDraftService;
use App\Services\Business\Extraction\ExtractionException;
use App\Services\Business\Extraction\InvalidUploadException;
use App\Services\Business\Extraction\UploadLimitException;
use App\Support\CorrelationId;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Owner-only endpoints of the AI business draft (3-05,
 * docs/design/business-extraction.md): menu uploads, start a run, poll it,
 * read the latest draft, and (3-06) approve it through BusinessDraftApplier.
 */
class BusinessDraftController extends Controller
{
    public const LOCK_PREFIX = BusinessDraftService::LOCK_PREFIX;

    private const LOCK_SECONDS = 10;

    public function __construct(private readonly BusinessDraftService $drafts) {}

    public function store(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('manageDraft', $businessListing);

        $validated = $request->validate([
            'website' => ['sometimes', 'boolean'],
            'uploadIds' => ['sometimes', 'array', 'max:'.(int) config('gocha.business_extraction.max_uploads_per_business', 10)],
            'uploadIds.*' => ['integer', 'distinct'],
        ]);

        if (! $this->drafts->canQueue()) {
            return $this->error(503, 'UNAVAILABLE', 'AI drafts are not available right now.', true);
        }
        if (! $this->drafts->ownerConsents($businessListing)) {
            return $this->error(403, 'AI_CONSENT_REQUIRED', 'Turn on AI features in Settings to get an AI draft.', false);
        }

        // Inputs: the latest finished website read (unless website=false) and
        // the chosen uploads (default: all of this business's uploads).
        $read = ($validated['website'] ?? true) ? $this->drafts->latestWebsiteRead($businessListing) : null;
        $uploads = $this->drafts->uploadsFor($businessListing);
        if (array_key_exists('uploadIds', $validated)) {
            $ids = array_map('intval', $validated['uploadIds']);
            $chosen = $uploads->whereIn('id', $ids)->values();
            if ($chosen->count() !== count($ids)) {
                throw ValidationException::withMessages(['uploadIds' => ['One of these files is no longer there. Reload and try again.']]);
            }
            $uploads = $chosen;
        }
        if ($read === null && $uploads->isEmpty()) {
            throw ValidationException::withMessages(['input' => ['Read your website or upload a menu or price list first.']]);
        }
        $problem = $this->drafts->runLimitProblem($uploads);
        if ($problem !== null) {
            throw ValidationException::withMessages(['uploadIds' => [$problem]]);
        }

        // One run at a time per business; the in-progress check, the limits
        // and the start under one short lock, as for the website reader.
        $lock = Cache::lock(self::LOCK_PREFIX.$businessListing->id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return $this->inProgress($this->drafts->activeFor($businessListing));
        }

        try {
            $active = $this->drafts->activeFor($businessListing);
            if ($active !== null) {
                return $this->inProgress($active);
            }

            $wait = $this->drafts->takeAllowance($businessListing, $request->user());
            if ($wait > 0) {
                return $this->error(429, 'RATE_LIMITED', 'Too many AI drafts. Try again in '.$wait.' seconds.', true, $wait);
            }

            $draft = $this->drafts->start($businessListing, $request->user(), $read, $uploads);
        } finally {
            $lock->release();
        }

        return response()->json(['businessDraft' => $draft->fresh()->toOwnerPayload(false)], 202);
    }

    public function latest(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('manageDraft', $businessListing);

        $draft = BusinessDraft::query()
            ->where('business_listing_id', $businessListing->id)
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'businessDraft' => $draft === null ? null : $this->drafts->expireIfStale($draft)->toOwnerPayload(),
        ]);
    }

    public function show(Request $request, BusinessListing $businessListing, BusinessDraft $businessDraft): JsonResponse
    {
        $this->authorize('manageDraft', $businessListing);
        abort_if((int) $businessDraft->business_listing_id !== (int) $businessListing->id, 404);

        return response()->json([
            'businessDraft' => $this->drafts->expireIfStale($businessDraft)->toOwnerPayload(),
        ]);
    }

    /**
     * The owner approves what they chose from a finished draft, in one call
     * (3-06). The applier checks every value again and writes all of it or
     * nothing; on success the draft and its uploads are deleted, so a second
     * call finds no draft (404). Errors are 422 keyed `fields.{name}`,
     * `items.{key}.{field}`, `googlePlaceId`, `listing`, `draft`, `approval`.
     */
    public function apply(Request $request, BusinessListing $businessListing, BusinessDraft $businessDraft, BusinessDraftApplier $applier): JsonResponse
    {
        $this->authorize('manageDraft', $businessListing);
        abort_if((int) $businessDraft->business_listing_id !== (int) $businessListing->id, 404);

        $outcome = $applier->apply(
            $request->user(),
            $businessDraft,
            $request->only(['fields', 'items', 'edits', 'googlePlaceId']),
        );

        return response()->json([
            'businessDraft' => $outcome['draft']->toOwnerPayload(),
            'listing' => $outcome['listing']->toOwnerPayload(),
            'items' => array_map(
                fn (CatalogItem $item) => $item->load('optionGroups.values')->toOwnerPayload(),
                $outcome['items'],
            ),
        ]);
    }

    public function uploads(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('manageDraft', $businessListing);

        return response()->json([
            'uploads' => $this->drafts->uploadsFor($businessListing)->map(fn (BusinessDraftUpload $u) => $u->toOwnerPayload())->values(),
        ]);
    }

    public function storeUpload(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('manageDraft', $businessListing);

        if (! $this->drafts->enabled()) {
            return $this->error(503, 'UNAVAILABLE', 'AI drafts are not available right now.', true);
        }
        if (! $this->drafts->ownerConsents($businessListing)) {
            return $this->error(403, 'AI_CONSENT_REQUIRED', 'Turn on AI features in Settings to get an AI draft.', false);
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.(int) config('gocha.business_extraction.upload_max_kb', 10240)],
        ]);

        try {
            $upload = $this->drafts->storeUpload($businessListing, $request->user(), $validated['file']);
        } catch (InvalidUploadException $e) {
            throw ValidationException::withMessages(['file' => [$e->userMessage()]]);
        } catch (UploadLimitException $e) {
            throw ValidationException::withMessages(['file' => ['You can keep up to '.$e->max.' files. Remove one first.']]);
        } catch (ExtractionException) {
            // Consent was withdrawn while the file was being stored; it is gone again.
            return $this->error(403, 'AI_CONSENT_REQUIRED', 'Turn on AI features in Settings to get an AI draft.', false);
        } catch (LockTimeoutException) {
            return $this->error(409, 'BUSY', 'Another change to these files is in progress. Try again.', true);
        }

        return response()->json(['upload' => $upload->toOwnerPayload()], 201);
    }

    public function destroyUpload(Request $request, BusinessListing $businessListing, BusinessDraftUpload $businessDraftUpload): JsonResponse
    {
        $this->authorize('manageDraft', $businessListing);
        abort_if((int) $businessDraftUpload->business_listing_id !== (int) $businessListing->id, 404);

        $this->drafts->deleteUpload($businessDraftUpload);

        return response()->json(['ok' => true]);
    }

    private function inProgress(?BusinessDraft $active): JsonResponse
    {
        return response()->json(['businessDraft' => $active?->toOwnerPayload(false)], 200);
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
