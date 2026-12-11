<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Services\Business\CatalogService;
use App\Support\BusinessListingStatus;
use App\Support\CatalogCurrency;
use App\Support\CatalogItemType;
use App\Support\CatalogOptionSelection;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
        $limits = config('catalog.limits');
        $required = $partial ? 'sometimes' : 'required';

        return [
            'type' => ['sometimes', 'string', Rule::in(CatalogItemType::all())],
            'name' => [$required, 'string', 'min:1', 'max:'.$limits['name_max']],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.$limits['description_max']],
            'priceMinor' => [$required, $this->minorUnits((int) $limits['max_price_minor'])],
            'currency' => [$required, 'string', 'size:3', Rule::in(CatalogCurrency::codes())],
            'available' => ['sometimes', 'boolean'],
            'stock' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.$limits['max_stock']],
            'durationMinutes' => [
                'sometimes',
                'nullable',
                'integer',
                'min:'.$limits['min_duration_minutes'],
                'max:'.$limits['max_duration_minutes'],
            ],
            'options' => ['sometimes', 'nullable', 'array', 'max:'.$limits['max_option_groups']],
            'options.*.id' => ['sometimes', 'nullable', 'integer'],
            'options.*.name' => ['required', 'string', 'min:1', 'max:'.$limits['option_name_max']],
            'options.*.required' => ['sometimes', 'boolean'],
            'options.*.selection' => ['required', 'string', Rule::in(CatalogOptionSelection::all())],
            'options.*.values' => ['required', 'array', 'min:1', 'max:'.$limits['max_option_values']],
            'options.*.values.*.id' => ['sometimes', 'nullable', 'integer'],
            'options.*.values.*.name' => ['required', 'string', 'min:1', 'max:'.$limits['option_name_max']],
            'options.*.values.*.priceDeltaMinor' => ['sometimes', $this->minorUnits((int) $limits['max_price_minor'])],
        ];
    }

    /**
     * Money in: a whole number of minor units, 0 to $max. A JSON float (12.5,
     * even 12.0) or a decimal string is refused, never rounded.
     */
    private function minorUnits(int $max): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($max) {
            $isWhole = is_int($value) || (is_string($value) && preg_match('/^\d{1,12}$/', $value) === 1);
            if (! $isWhole) {
                $fail('The amount must be a whole number of the currency\'s smallest unit (for example cents).');

                return;
            }
            $number = (int) $value;
            if ($number < 0 || $number > $max) {
                $fail("The amount must be between 0 and {$max}.");
            }
        };
    }
}
