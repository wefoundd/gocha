<?php

namespace App\Services\Business;

use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\CatalogOptionGroup;
use App\Models\CatalogOptionValue;
use App\Support\CatalogItemType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Business catalog CRUD (3-09, docs/design/catalog.md).
 *
 * Every write runs in one transaction with the business row locked, so two
 * concurrent writes cannot break the one-currency rule, the item cap or the
 * sort order. Stock is never decremented here: that is the order flow (3-10).
 */
class CatalogService
{
    private const PHOTO_FOLDER = 'catalog-items';

    /**
     * Every live item of the business, unavailable ones included, in order.
     *
     * @return Collection<int, CatalogItem>
     */
    public function ownerItems(BusinessListing $listing): Collection
    {
        return $this->itemsQuery($listing)->get();
    }

    /**
     * Items a customer may see: available, not deleted. The caller checks that
     * the business itself is approved.
     *
     * @return Collection<int, CatalogItem>
     */
    public function publicItems(BusinessListing $listing): Collection
    {
        return $this->itemsQuery($listing)->where('is_available', true)->get();
    }

    /** The one currency the business's live items use, or null when it has none. */
    public function currencyFor(BusinessListing $listing): ?string
    {
        return CatalogItem::query()
            ->where('business_listing_id', $listing->id)
            ->orderBy('id')
            ->value('currency');
    }

    /**
     * @param  array<string, mixed>  $data  validated request data (camelCase keys)
     */
    public function create(BusinessListing $listing, array $data): CatalogItem
    {
        return DB::transaction(function () use ($listing, $data) {
            $this->lockBusiness($listing);

            $live = CatalogItem::query()->where('business_listing_id', $listing->id)->count();
            if ($live >= (int) config('catalog.limits.max_items')) {
                throw ValidationException::withMessages([
                    'catalog' => ['This catalog already has the maximum number of items.'],
                ]);
            }

            $this->assertCurrency($listing, $data['currency'], null);

            $state = $this->resolveTypeFields(
                $data['type'] ?? CatalogItemType::PRODUCT,
                array_key_exists('stock', $data) ? $data['stock'] : null,
                $data['durationMinutes'] ?? null,
            );

            $nextOrder = (int) CatalogItem::withTrashed()
                ->where('business_listing_id', $listing->id)
                ->max('sort_order') + 1;

            $item = CatalogItem::query()->create([
                'business_listing_id' => $listing->id,
                'type' => $state['type'],
                'name' => trim((string) $data['name']),
                'description' => $this->cleanDescription($data['description'] ?? null),
                'price_minor' => (int) $data['priceMinor'],
                'currency' => $data['currency'],
                'is_available' => (bool) ($data['available'] ?? true),
                'stock' => $state['stock'],
                'duration_minutes' => $state['duration'],
                'sort_order' => $nextOrder,
            ]);

            if (array_key_exists('options', $data)) {
                $this->syncOptions($item, $data['options'] ?? []);
            }

            return $this->fresh($item);
        });
    }

    /**
     * Partial update: only the keys present in $data change.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(CatalogItem $item, array $data): CatalogItem
    {
        return DB::transaction(function () use ($item, $data) {
            $this->lockBusiness($item->business);
            // Re-read under a row lock so a 3-10 stock decrement in flight is
            // never overwritten by a stale copy.
            $locked = CatalogItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('currency', $data) && $data['currency'] !== $locked->currency) {
                $this->assertCurrency($locked->business, $data['currency'], $locked->id);
            }

            $state = $this->resolveTypeFields(
                $data['type'] ?? $locked->type,
                array_key_exists('stock', $data) ? $data['stock'] : $locked->stock,
                array_key_exists('durationMinutes', $data) ? $data['durationMinutes'] : $locked->duration_minutes,
            );

            $changes = [
                'type' => $state['type'],
                'stock' => $state['stock'],
                'duration_minutes' => $state['duration'],
            ];
            if (array_key_exists('name', $data)) {
                $changes['name'] = trim((string) $data['name']);
            }
            if (array_key_exists('description', $data)) {
                $changes['description'] = $this->cleanDescription($data['description']);
            }
            if (array_key_exists('priceMinor', $data)) {
                $changes['price_minor'] = (int) $data['priceMinor'];
            }
            if (array_key_exists('currency', $data)) {
                $changes['currency'] = $data['currency'];
            }
            if (array_key_exists('available', $data)) {
                $changes['is_available'] = (bool) $data['available'];
            }

            $locked->forceFill($changes)->save();

            if (array_key_exists('options', $data)) {
                $this->syncOptions($locked, $data['options'] ?? []);
            }

            return $this->fresh($locked);
        });
    }

    public function setAvailability(CatalogItem $item, bool $available): CatalogItem
    {
        CatalogItem::query()->whereKey($item->id)->update([
            'is_available' => $available,
            'updated_at' => now(),
        ]);

        return $this->fresh($item);
    }

    /**
     * New order of every live item. The list must name each live item exactly
     * once, so a stale client cannot drop or duplicate an item.
     *
     * @param  list<int>  $ids
     * @return Collection<int, CatalogItem>
     */
    public function reorder(BusinessListing $listing, array $ids): Collection
    {
        return DB::transaction(function () use ($listing, $ids) {
            $this->lockBusiness($listing);

            $live = CatalogItem::query()
                ->where('business_listing_id', $listing->id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values()
                ->all();
            $given = array_map('intval', $ids);
            $sorted = $given;
            sort($sorted);

            if ($sorted !== $live) {
                throw ValidationException::withMessages([
                    'ids' => ['The list must contain every item of this catalog exactly once. Reload and try again.'],
                ]);
            }

            foreach ($given as $position => $id) {
                CatalogItem::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }

            return $this->ownerItems($listing);
        });
    }

    /**
     * Soft delete: the row stays for orders that point at it (3-10); the photo
     * stays too. The business is locked first, as for every write here:
     * setting `deleted_at` rewrites the item's (business_listing_id,
     * deleted_at, sort_order) entry, the business foreign key's index, and
     * InnoDB then takes a shared lock on the business row, after the item.
     * An account or business deletion holds the business and locks the item
     * when an order gives its stock back (docs/design/orders.md section 5).
     * Locked by the item's business id, not through `$item->business`: a
     * business deleted meanwhile is then no row to lock, not a TypeError.
     */
    public function delete(CatalogItem $item): void
    {
        DB::transaction(function () use ($item) {
            BusinessListing::query()->whereKey($item->business_listing_id)->lockForUpdate()->first(['id']);
            $item->delete();
        });
    }

    public function storePhoto(CatalogItem $item, string $contents, string $extension): CatalogItem
    {
        $old = $item->photo_path;
        $path = self::PHOTO_FOLDER.'/'.$item->business_listing_id.'/'.$item->id.'-'.Str::random(10).'.'.$extension;
        Storage::disk('public')->put($path, $contents);

        $item->forceFill(['photo_path' => $path])->save();

        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return $this->fresh($item);
    }

    public function removePhoto(CatalogItem $item): CatalogItem
    {
        if ($item->photo_path) {
            Storage::disk('public')->delete($item->photo_path);
            $item->forceFill(['photo_path' => null])->save();
        }

        return $this->fresh($item);
    }

    /**
     * Photo files of every item, deleted ones included. Used when the whole
     * listing or account goes away (the rows go with the database cascade).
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

        return CatalogItem::withTrashed()
            ->whereIn('business_listing_id', $ids)
            ->whereNotNull('photo_path')
            ->pluck('photo_path')
            ->filter(fn ($path) => is_string($path) && $path !== '')
            ->values()
            ->all();
    }

    public function deletePhotosFor(BusinessListing $listing): void
    {
        $paths = $this->photoPathsFor([$listing->id]);
        if ($paths !== []) {
            Storage::disk('public')->delete($paths);
        }
    }

    private function itemsQuery(BusinessListing $listing)
    {
        return CatalogItem::query()
            ->where('business_listing_id', $listing->id)
            ->with('optionGroups.values')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    private function fresh(CatalogItem $item): CatalogItem
    {
        return CatalogItem::query()->with('optionGroups.values')->findOrFail($item->id);
    }

    private function lockBusiness(BusinessListing $listing): void
    {
        BusinessListing::query()->whereKey($listing->id)->lockForUpdate()->first();
    }

    /**
     * One currency per business for now (PLAN Q13). An item may only change
     * the currency when it is the business's only live item.
     */
    private function assertCurrency(BusinessListing $listing, string $currency, ?int $exceptItemId): void
    {
        $other = CatalogItem::query()
            ->where('business_listing_id', $listing->id)
            ->when($exceptItemId !== null, fn ($query) => $query->whereKeyNot($exceptItemId))
            ->where('currency', '!=', $currency)
            ->value('currency');

        if ($other !== null) {
            throw ValidationException::withMessages([
                'currency' => ["This catalog is priced in {$other}. Every item must use {$other}."],
            ]);
        }
    }

    /**
     * A service has a duration and no stock; a product has no duration.
     *
     * @return array{type: string, stock: ?int, duration: ?int}
     */
    private function resolveTypeFields(string $type, mixed $stock, mixed $duration): array
    {
        if ($type === CatalogItemType::SERVICE) {
            if ($duration === null) {
                throw ValidationException::withMessages([
                    'durationMinutes' => ['A service needs a duration.'],
                ]);
            }
            if ($stock !== null) {
                throw ValidationException::withMessages([
                    'stock' => ['A service has no stock. Leave it empty.'],
                ]);
            }

            return ['type' => $type, 'stock' => null, 'duration' => (int) $duration];
        }

        if ($duration !== null) {
            throw ValidationException::withMessages([
                'durationMinutes' => ['Only a service has a duration.'],
            ]);
        }

        return ['type' => $type, 'stock' => $stock === null ? null : (int) $stock, 'duration' => null];
    }

    private function cleanDescription(mixed $description): ?string
    {
        $text = trim((string) ($description ?? ''));

        return $text === '' ? null : $text;
    }

    /**
     * Replace the item's option groups with $groups. A group or value that
     * carries an `id` of this item is updated in place (so an id a customer's
     * open card holds stays valid); ones without an id are created; ones left
     * out are deleted.
     *
     * @param  list<array<string, mixed>>  $groups
     */
    private function syncOptions(CatalogItem $item, array $groups): void
    {
        $existing = CatalogOptionGroup::query()
            ->where('catalog_item_id', $item->id)
            ->with('values')
            ->get()
            ->keyBy('id');
        $keepGroups = [];

        foreach (array_values($groups) as $gIndex => $groupData) {
            $groupId = isset($groupData['id']) ? (int) $groupData['id'] : null;
            if ($groupId !== null && ! $existing->has($groupId)) {
                throw ValidationException::withMessages([
                    "options.{$gIndex}.id" => ['This option group does not belong to the item.'],
                ]);
            }

            $group = $groupId !== null ? $existing->get($groupId) : new CatalogOptionGroup(['catalog_item_id' => $item->id]);
            $group->forceFill([
                'catalog_item_id' => $item->id,
                'name' => trim((string) $groupData['name']),
                'is_required' => (bool) ($groupData['required'] ?? false),
                'selection' => $groupData['selection'],
                'sort_order' => $gIndex + 1,
            ])->save();
            $keepGroups[] = $group->id;

            $existingValues = $groupId !== null ? $group->values->keyBy('id') : collect();
            $keepValues = [];
            foreach (array_values($groupData['values']) as $vIndex => $valueData) {
                $valueId = isset($valueData['id']) ? (int) $valueData['id'] : null;
                if ($valueId !== null && ! $existingValues->has($valueId)) {
                    throw ValidationException::withMessages([
                        "options.{$gIndex}.values.{$vIndex}.id" => ['This option does not belong to the group.'],
                    ]);
                }

                $value = $valueId !== null ? $existingValues->get($valueId) : new CatalogOptionValue;
                $value->forceFill([
                    'catalog_option_group_id' => $group->id,
                    'name' => trim((string) $valueData['name']),
                    'price_delta_minor' => (int) ($valueData['priceDeltaMinor'] ?? 0),
                    'sort_order' => $vIndex + 1,
                ])->save();
                $keepValues[] = $value->id;
            }

            CatalogOptionValue::query()
                ->where('catalog_option_group_id', $group->id)
                ->whereNotIn('id', $keepValues)
                ->delete();
        }

        $dropped = CatalogOptionGroup::query()
            ->where('catalog_item_id', $item->id)
            ->whereNotIn('id', $keepGroups === [] ? [0] : $keepGroups)
            ->pluck('id');
        if ($dropped->isNotEmpty()) {
            CatalogOptionValue::query()->whereIn('catalog_option_group_id', $dropped)->delete();
            CatalogOptionGroup::query()->whereIn('id', $dropped)->delete();
        }
    }
}
