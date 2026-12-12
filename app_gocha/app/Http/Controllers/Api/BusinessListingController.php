<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Rules\SniffedUpload;
use App\Services\Business\BusinessListingService;
use App\Services\Business\GoogleBusinessImportService;
use App\Support\BusinessContact;
use App\Support\BusinessListingStatus;
use App\Support\OpeningHours;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BusinessListingController extends Controller
{
    public function __construct(
        private readonly BusinessListingService $businesses,
        private readonly GoogleBusinessImportService $googleImport,
    ) {}

    private const INDEX_DEFAULT_LIMIT = 20;

    private const INDEX_MAX_LIMIT = 50;

    /**
     * Public directory of approved listings (3-01). Optional `q` (name,
     * description, address or category label), `category` (an id from
     * config/business.php), `page` and `limit`. Ordered by name, then id.
     * `categories` lists the categories that have approved listings (with
     * counts, ignoring `q`/`category`) so the app shows only useful filters.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'category' => ['sometimes', 'nullable', 'string', Rule::in(config('business.industries', []))],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::INDEX_MAX_LIMIT],
        ]);

        $limit = (int) ($validated['limit'] ?? self::INDEX_DEFAULT_LIMIT);
        $page = (int) ($validated['page'] ?? 1);
        $search = trim((string) ($validated['q'] ?? ''));
        $category = $validated['category'] ?? null;

        $query = BusinessListing::query()
            ->where('status', BusinessListingStatus::APPROVED)
            ->when($category, fn ($inner) => $inner->where('category', $category))
            ->when($search !== '', function ($inner) use ($search) {
                // `!` escapes LIKE wildcards the same way on MySQL and SQLite.
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
                $categoryMatches = $this->categoriesMatching($search);
                $inner->where(function ($match) use ($like, $categoryMatches) {
                    $match->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(description) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(address) LIKE ? ESCAPE '!'", [$like]);
                    if ($categoryMatches !== []) {
                        $match->orWhereIn('category', $categoryMatches);
                    }
                });
            });

        $rows = $query
            ->with('coverPhoto')
            ->orderBy('name')
            ->orderBy('id')
            ->offset(($page - 1) * $limit)
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $listings = $rows->take($limit)
            ->map(fn (BusinessListing $listing) => $listing->toPublicPayload())
            ->values();

        return response()->json([
            'listings' => $listings,
            'paging' => [
                'page' => $page,
                'limit' => $limit,
                'hasMore' => $hasMore,
                'nextPage' => $hasMore ? $page + 1 : null,
            ],
            'categories' => $this->categoriesInUse(),
        ]);
    }

    /**
     * Category ids whose id or English label contains the search text, so
     * "coffee" finds cafes.
     *
     * @return list<string>
     */
    private function categoriesMatching(string $search): array
    {
        $needle = mb_strtolower($search);
        $labels = config('business.industry_labels', []);

        return collect(config('business.industries', []))
            ->filter(fn (string $id) => str_contains(str_replace('_', ' ', $id), $needle)
                || str_contains(mb_strtolower((string) ($labels[$id] ?? '')), $needle))
            ->values()
            ->all();
    }

    /** @return list<array{id: string, label: string, count: int}> */
    private function categoriesInUse(): array
    {
        $labels = config('business.industry_labels', []);
        $known = config('business.industries', []);

        return BusinessListing::query()
            ->where('status', BusinessListingStatus::APPROVED)
            ->whereNotNull('category')
            ->selectRaw('category, COUNT(*) as aggregate')
            ->groupBy('category')
            ->get()
            ->filter(fn ($row) => in_array($row->category, $known, true))
            ->map(fn ($row) => [
                'id' => (string) $row->category,
                'label' => (string) ($labels[$row->category] ?? $row->category),
                'count' => (int) $row->aggregate,
            ])
            ->sortBy([['count', 'desc'], ['label', 'asc']])
            ->values()
            ->all();
    }

    public function industries(): JsonResponse
    {
        $labels = config('business.industry_labels', []);
        $industries = collect(config('business.industries', []))
            ->map(fn (string $id) => [
                'id' => $id,
                'label' => $labels[$id] ?? $id,
            ])
            ->values();

        return response()->json(['industries' => $industries]);
    }

    public function show(string $slug): JsonResponse
    {
        $listing = BusinessListing::query()
            ->where('slug', $slug)
            ->where('status', BusinessListingStatus::APPROVED)
            ->firstOrFail();

        return response()->json([
            // The gallery (3-07) only on the business page, not in directory rows.
            'listing' => $listing->toPublicPayload() + [
                'photos' => $listing->publicPhotosPayload(),
                // 3-14: Stripe lets this business charge cards right now.
                'acceptsPayments' => app(\App\Services\Payments\PaymentTerms::class)->accepts($listing),
            ],
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $listings = BusinessListing::query()
            ->where('owner_user_id', $request->user()->id)
            ->with('coverPhoto')
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (BusinessListing $listing) => $listing->toOwnerPayload())
            ->values();

        return response()->json(['listings' => $listings]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateListingInput($request);
        $submit = (bool) ($validated['submit'] ?? true);

        $listing = $this->businesses->create($request->user(), $validated, $submit);

        return response()->json([
            'listing' => $listing->toOwnerPayload(),
            'message' => $submit
                ? 'Business listing submitted for review.'
                : 'Draft saved.',
        ], 201);
    }

    public function update(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $validated = $this->validateListingInput($request, partial: true);
        $listing = $this->businesses->update($businessListing, $validated);

        return response()->json(['listing' => $listing->toOwnerPayload()]);
    }

    public function saveDraft(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $validated = $this->validateListingInput($request, partial: true);
        $listing = $this->businesses->saveDraft($businessListing, $validated);

        return response()->json([
            'listing' => $listing->toOwnerPayload(),
            'message' => 'Draft saved.',
        ]);
    }

    public function submit(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $listing = $this->businesses->submitForReview($businessListing);

        return response()->json([
            'listing' => $listing->toOwnerPayload(),
            'message' => 'Submitted for review.',
        ]);
    }

    public function unpublish(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $listing = $this->businesses->unpublish($businessListing);

        return response()->json([
            'listing' => $listing->toOwnerPayload(),
            'message' => 'Listing unpublished.',
        ]);
    }

    /** The owner turns customer messages on or off (3-02); works on a live listing too. */
    public function setChat(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $businessListing->forceFill(['chat_enabled' => (bool) $validated['enabled']])->save();

        return response()->json(['listing' => $businessListing->fresh()->toOwnerPayload()]);
    }

    /**
     * The owner turns the automated business assistant on or off (4-10,
     * docs/design/ai-pipeline.md section 18). Owner only; any status (it only
     * answers while the listing is approved and open for messages). Turning it
     * on is the business's consent to automated answers from its profile and
     * catalog. Off takes effect at once: a queued answer checks it again.
     */
    public function setAssistant(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $businessListing->forceFill(['assistant_enabled' => (bool) $validated['enabled']])->save();

        return response()->json(['listing' => $businessListing->fresh()->toOwnerPayload()]);
    }

    public function destroy(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $this->businesses->delete($businessListing);

        return response()->json(['message' => 'Listing deleted.']);
    }

    public function uploadCover(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $validated = $request->validate([
            'cover' => SniffedUpload::image(4096),
        ]);

        $file = $validated['cover'];
        $extension = strtolower($file->extension() ?: 'jpg');
        $listing = $this->businesses->storeCoverPhoto(
            $businessListing,
            $file->getContent(),
            $extension,
        );

        return response()->json(['listing' => $listing->toOwnerPayload()]);
    }

    public function uploadLogo(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        $validated = $request->validate([
            'logo' => SniffedUpload::image(4096),
        ]);

        $file = $validated['logo'];
        $extension = strtolower($file->extension() ?: 'jpg');
        $listing = $this->businesses->storeLogoPhoto(
            $businessListing,
            $file->getContent(),
            $extension,
        );

        return response()->json(['listing' => $listing->toOwnerPayload()]);
    }

    public function importGoogle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:512', 'url'],
        ]);

        $imported = $this->googleImport->importFromUrl($validated['url']);

        return response()->json(['import' => $imported]);
    }

    /**
     * Retired: Google Places policy only allows storing place_id, so Gocha no
     * longer fetches or stores Google reviews. Kept as a no-op so shipped app
     * builds that still show "Pull Google reviews" get a valid response.
     */
    public function syncReviews(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorizeOwner($request, $businessListing);

        return response()->json([
            'listing' => $businessListing->toOwnerPayload(),
            'reviews' => [],
            'syncedAt' => null,
        ]);
    }

    private function validateListingInput(Request $request, bool $partial = false): array
    {
        $this->normalizeListingInput($request);

        $industries = config('business.industries', []);

        // logo_import_path / cover_import_path (Google Places photos) are no
        // longer accepted. Older app builds may still send them; with no rule
        // they are dropped from the validated data and never copied.
        $rules = [
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:80', Rule::in($industries)],
            'description' => ['nullable', 'string', 'max:2000'],
            'address' => ['nullable', 'string', 'max:255'],
            // 3-05: public contact details and opening hours (App\Support\OpeningHours).
            'phone' => ['nullable', 'string', 'max:32', function (string $attribute, mixed $value, \Closure $fail) {
                if ($value !== null && ! BusinessContact::isPhone($value)) {
                    $fail('Enter a phone number with 6 to 15 digits.');
                }
            }],
            'email' => ['nullable', 'string', 'max:254', function (string $attribute, mixed $value, \Closure $fail) {
                if ($value !== null && ! BusinessContact::isEmail($value)) {
                    $fail('Enter a valid email address.');
                }
            }],
            'opening_hours' => ['nullable', 'array', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_array($value) && ! OpeningHours::allValid($value, (int) config('gocha.business_extraction.max_hours_entries', 21))) {
                    $fail('Each opening time needs a day (mon to sun) and times as HH:MM, at most 3 a day.');
                }
            }],
            'no_physical_address' => ['nullable', 'boolean'],
            'website' => ['nullable', 'string', 'max:255', 'url'],
            'google_business_url' => ['nullable', 'string', 'max:512', 'url'],
            'google_place_id' => ['nullable', 'string', 'max:128'],
            'submit' => ['nullable', 'boolean'],
        ];

        $validated = $request->validate($rules);
        $noAddress = (bool) ($validated['no_physical_address'] ?? false);
        $address = trim((string) ($validated['address'] ?? ''));
        $placeId = trim((string) ($validated['google_place_id'] ?? ''));
        if (! $noAddress && $address !== '' && $placeId === '') {
            throw ValidationException::withMessages([
                'google_place_id' => ['Select a suggested address from Google.'],
            ]);
        }

        return $validated;
    }

    private function authorizeOwner(Request $request, BusinessListing $listing): void
    {
        if ($listing->owner_user_id !== $request->user()->id) {
            abort(403, 'You can only manage your own business listings.');
        }
    }

    private function normalizeListingInput(Request $request): void
    {
        foreach (['website', 'google_business_url'] as $field) {
            if (! $request->has($field)) {
                continue;
            }

            $value = trim((string) $request->input($field));
            if ($value === '') {
                $request->merge([$field => null]);

                continue;
            }

            if ($field === 'website' && ! preg_match('/^https?:\/\//i', $value)) {
                $request->merge([$field => 'https://'.$value]);
            }
        }

        if ($request->has('category')) {
            $category = trim((string) $request->input('category'));
            $request->merge(['category' => $category === '' ? null : $category]);
        }
    }
}
