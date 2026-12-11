<?php

namespace Tests\Support;

use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\CatalogOptionGroup;
use App\Models\Order;
use App\Models\User;
use App\Services\Commerce\CommerceService;
use App\Support\BusinessListingStatus;
use App\Support\CatalogItemType;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Shared set-up for the order and reservation tests (3-10). */
trait CommerceFixtures
{
    protected function listing(User $owner, string $status = BusinessListingStatus::APPROVED): BusinessListing
    {
        $name = 'Shop '.Str::random(6);

        return BusinessListing::query()->create([
            'owner_user_id' => $owner->id,
            'submitted_by_user_id' => $owner->id,
            'slug' => Str::slug($name),
            'name' => $name,
            'status' => $status,
            'chat_enabled' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function product(BusinessListing $listing, array $overrides = []): CatalogItem
    {
        return CatalogItem::query()->create(array_merge([
            'business_listing_id' => $listing->id,
            'type' => CatalogItemType::PRODUCT,
            'name' => 'Margherita',
            'price_minor' => 1250,
            'currency' => 'USD',
            'is_available' => true,
            'stock' => null,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function service(BusinessListing $listing, array $overrides = []): CatalogItem
    {
        return CatalogItem::query()->create(array_merge([
            'business_listing_id' => $listing->id,
            'type' => CatalogItemType::SERVICE,
            'name' => 'Haircut',
            'price_minor' => 3000,
            'currency' => 'USD',
            'is_available' => true,
            'duration_minutes' => 60,
        ], $overrides));
    }

    /**
     * @param  array<string, int>  $values  name => price delta
     * @return array<string, int> value name => id
     */
    protected function optionGroup(CatalogItem $item, string $name, bool $required, string $selection, array $values): array
    {
        $group = CatalogOptionGroup::query()->create([
            'catalog_item_id' => $item->id,
            'name' => $name,
            'is_required' => $required,
            'selection' => $selection,
        ]);

        $ids = [];
        foreach ($values as $valueName => $delta) {
            $ids[$valueName] = $group->values()->create(['name' => $valueName, 'price_delta_minor' => $delta])->id;
        }

        return $ids;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $overrides
     */
    protected function placeOrder(User $customer, BusinessListing $listing, array $lines, array $overrides = []): TestResponse
    {
        return $this->actingAs($customer)->postJson("/api/businesses/{$listing->id}/orders", array_merge([
            'idempotencyKey' => 'key-'.Str::random(12),
            'fulfilment' => 'pickup',
            'lines' => $lines,
        ], $overrides));
    }

    /** The payment webhook's call (3-14), which no HTTP route exposes. */
    protected function pay(int $orderId): Order
    {
        $order = Order::query()->findOrFail($orderId);

        return app(CommerceService::class)->markOrderPaid(
            $orderId,
            'pi_test_'.$orderId,
            (int) $order->total_minor,
            (string) $order->currency,
        );
    }

    protected function stock(CatalogItem $item): ?int
    {
        return CatalogItem::withTrashed()->findOrFail($item->id)->stock;
    }
}
