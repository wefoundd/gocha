<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Services\Business\CatalogService;
use App\Support\BusinessListingStatus;
use App\Support\CatalogCurrency;
use App\Support\CatalogItemRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Business catalog (3-09, docs/design/catalog.md).
 *
 * Owner routes live under /businesses/mine/{id}/catalog and are authorised by
 * BusinessListingPolicy::manageCatalog. The public read returns only available
 * items of an approved business. Money is integer minor units in and out.
 */
class CatalogController extends Controller
{
    public function __construct(private readonly CatalogService $catalog) {}

    /** GET /businesses/{business}/catalog: public; {business} is the slug (or the numeric id). */
    public function showPublic(string $business): JsonResponse
    {
        $listing = BusinessListing::query()
            ->where('status', BusinessListingStatus::APPROVED)
            ->where('slug', $business)
            ->first();

        if ($listing === null && ctype_digit($business)) {
            $listing = BusinessListing::query()
                ->where('status', BusinessListingStatus::APPROVED)
                ->whereKey((int) $business)
                ->first();
        }

        abort_if($listing === null, 404);

        $items = $this->catalog->publicItems($listing);

        return response()->json([
            'businessId' => $listing->id,
            'currency' => $items->first()?->currency,
            'items' => $items->map(fn (CatalogItem $item) => $item->toPublicPayload())->values(),
        ]);
    }

    public function index(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('manageCatalog', $businessListing);

        return response()->json($this->ownerCatalog($businessListing));
    }

    public function store(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('manageCatalog', $businessListing);

        $data = $request->validate($this->itemRules(partial: false));
        $item = $this->catalog->create($businessListing, $data);

        return response()->json(['item' => $item->toOwnerPayload()], 201);
    }

    public function update(Request $request, BusinessListing $businessListing, CatalogItem $catalogItem): JsonResponse
    {
        $this->authorize('manageCatalog', $businessListing);
        $this->assertBelongs($businessListing, $catalogItem);

        $data = $request->validate($this->itemRules(partial: true));
        $item = $this->catalog->update($catalogItem, $data);

        return response()->json(['item' => $item->toOwnerPayload()]);
    }

    public function availability(Request $request, BusinessListing $businessListing, CatalogItem $catalogItem): JsonResponse
    {
        $this->authorize('manageCatalog', $businessListing);
        $this->assertBelongs($businessListing, $catalogItem);

        $data = $request->validate(['available' => ['required', 'boolean']]);
        $item = $this->catalog->setAvailability($catalogItem, (bool) $data['available']);

        return response()->json(['item' => $item->toOwnerPayload()]);
    }

    public function reorder(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('manageCatalog', $businessListing);

        $data = $request->validate([
            'ids' => ['present', 'array', 'max:'.(int) config('catalog.limits.max_items')],
            'ids.*' => ['integer', 'distinct'],
        ]);
        $this->catalog->reorder($businessListing, $data['ids']);

        return response()->json($this->ownerCatalog($businessListing));
    }

    public function uploadPhoto(Request $request, BusinessListing $businessListing, CatalogItem $catalogItem): JsonResponse
    {
        $this->authorize('manageCatalog', $businessListing);
        $this->assertBelongs($businessListing, $catalogItem);

        $data = $request->validate([
            'photo' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:'.(int) config('catalog.limits.photo_max_kb'),
            ],
        ]);
        $file = $data['photo'];
        $extension = strtolower($file->extension() ?: 'jpg');
        $item = $this->catalog->storePhoto($catalogItem, $file->getContent(), $extension);

        return response()->json(['item' => $item->toOwnerPayload()]);
    }

    public function removePhoto(Request $request, BusinessListing $businessListing, CatalogItem $catalogItem): JsonResponse
    {
        $this->authorize('manageCatalog', $businessListing);
        $this->assertBelongs($businessListing, $catalogItem);

        $item = $this->catalog->removePhoto($catalogItem);

        return response()->json(['item' => $item->toOwnerPayload()]);
    }

    public function destroy(Request $request, BusinessListing $businessListing, CatalogItem $catalogItem): JsonResponse
    {
        $this->authorize('manageCatalog', $businessListing);
        $this->assertBelongs($businessListing, $catalogItem);

        $this->catalog->delete($catalogItem);

        return response()->json(['ok' => true]);
    }

    /**
     * @return array{businessId: int, currency: ?string, currencies: list<array{code: string, decimals: int}>, limits: array<string, int>, items: mixed}
     */
    private function ownerCatalog(BusinessListing $listing): array
    {
        $items = $this->catalog->ownerItems($listing);

        return [
            'businessId' => $listing->id,
            // Every item uses this currency; null until the first item exists.
            'currency' => $this->catalog->currencyFor($listing),
            'currencies' => collect(CatalogCurrency::codes())
                ->map(fn (string $code) => ['code' => $code, 'decimals' => CatalogCurrency::decimals($code)])
                ->values()
                ->all(),
            'limits' => [
                'maxItems' => (int) config('catalog.limits.max_items'),
                'maxPriceMinor' => (int) config('catalog.limits.max_price_minor'),
                'maxStock' => (int) config('catalog.limits.max_stock'),
                'minDurationMinutes' => (int) config('catalog.limits.min_duration_minutes'),
                'maxDurationMinutes' => (int) config('catalog.limits.max_duration_minutes'),
            ],
            'items' => $items->map(fn (CatalogItem $item) => $item->toOwnerPayload())->values(),
        ];
    }

    /** Route model binding is not scoped: the item must belong to this business. */
    private function assertBelongs(BusinessListing $listing, CatalogItem $item): void
    {
        abort_if((int) $item->business_listing_id !== (int) $listing->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function itemRules(bool $partial): array
    {
        return CatalogItemRules::rules($partial);
    }
}
