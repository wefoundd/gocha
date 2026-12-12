<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\User;
use App\Services\Business\CatalogService;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Business catalog (3-09): owner-only writes, server-side validation, money in
 * integer minor units, one currency per business, public read rules, soft delete.
 */
class CatalogTest extends TestCase
{
    use RefreshDatabase;

    private function listing(User $owner, string $status = BusinessListingStatus::APPROVED): BusinessListing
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

    private function base(BusinessListing $listing): string
    {
        return "/api/businesses/mine/{$listing->id}/catalog";
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Margherita',
            'description' => 'Tomato, mozzarella, basil',
            'priceMinor' => 1250,
            'currency' => 'USD',
        ], $overrides);
    }

    private function createItem(User $owner, BusinessListing $listing, array $overrides = []): int
    {
        return (int) $this->actingAs($owner)
            ->postJson($this->base($listing), $this->item($overrides))
            ->assertCreated()
            ->json('item.id');
    }

    // ---- Authorisation -------------------------------------------------

    public function test_only_the_owner_can_manage_the_catalog(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $listing = $this->listing($owner);
        $id = $this->createItem($owner, $listing);
        $base = $this->base($listing);

        foreach ([$other, $admin] as $user) {
            $this->actingAs($user)->getJson($base)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            $this->actingAs($user)->postJson($base, $this->item())->assertForbidden();
            $this->actingAs($user)->putJson("{$base}/{$id}", ['priceMinor' => 1])->assertForbidden();
            $this->actingAs($user)->postJson("{$base}/{$id}/availability", ['available' => false])->assertForbidden();
            $this->actingAs($user)->postJson("{$base}/reorder", ['ids' => [$id]])->assertForbidden();
            $this->actingAs($user)->deleteJson("{$base}/{$id}")->assertForbidden();
            $this->actingAs($user)->postJson("{$base}/{$id}/photo", [
                'photo' => UploadedFile::fake()->image('x.jpg', 10, 10),
            ])->assertForbidden();
        }

        $item = CatalogItem::query()->findOrFail($id);
        $this->assertSame(1250, $item->price_minor);
        $this->assertTrue($item->is_available);
        $this->assertNull($item->deleted_at);
        $this->assertSame(1, CatalogItem::query()->count());
    }

    public function test_guests_cannot_reach_owner_routes(): void
    {
        $listing = $this->listing(User::factory()->create());

        $this->getJson($this->base($listing))->assertUnauthorized();
        $this->postJson($this->base($listing), $this->item())->assertUnauthorized();
    }

    public function test_an_item_of_another_business_cannot_be_reached_through_my_business(): void
    {
        $owner = User::factory()->create();
        $victim = User::factory()->create();
        $mine = $this->listing($owner);
        $theirs = $this->listing($victim);
        $theirItem = $this->createItem($victim, $theirs);
        $base = $this->base($mine);

        $this->actingAs($owner)->putJson("{$base}/{$theirItem}", ['priceMinor' => 1])->assertNotFound();
        $this->actingAs($owner)->postJson("{$base}/{$theirItem}/availability", ['available' => false])->assertNotFound();
        $this->actingAs($owner)->deleteJson("{$base}/{$theirItem}")->assertNotFound();

        $this->assertSame(1250, CatalogItem::query()->findOrFail($theirItem)->price_minor);
        $this->assertNull(CatalogItem::query()->findOrFail($theirItem)->deleted_at);
    }

    // ---- Validation and money ------------------------------------------

    public function test_prices_are_whole_minor_units_and_never_floats(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $base = $this->base($listing);

        // (12.0 is not listed: JSON cannot tell it from 12.)
        foreach ([12.5, 12.25, '12.50', '1e3', -1, true, null, 100_000_000] as $bad) {
            $this->actingAs($owner)->postJson($base, $this->item(['priceMinor' => $bad]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('priceMinor');
        }

        $this->actingAs($owner)->postJson($base, $this->item(['priceMinor' => 1999]))
            ->assertCreated()
            ->assertJsonPath('item.priceMinor', 1999)
            ->assertJsonPath('item.currencyDecimals', 2);
        $this->actingAs($owner)->postJson($base, $this->item(['priceMinor' => 0, 'name' => 'Free water']))
            ->assertCreated()
            ->assertJsonPath('item.priceMinor', 0);

        $this->assertSame([1999, 0], CatalogItem::query()->orderBy('id')->pluck('price_minor')->all());
    }

    public function test_zero_decimal_currency_keeps_its_amount(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);

        $this->actingAs($owner)->postJson($this->base($listing), $this->item([
            'currency' => 'JPY',
            'priceMinor' => 1200,
            'options' => [[
                'name' => 'Size',
                'selection' => 'single',
                'required' => true,
                'values' => [
                    ['name' => 'Regular', 'priceDeltaMinor' => 0],
                    ['name' => 'Large', 'priceDeltaMinor' => 150],
                ],
            ]],
        ]))
            ->assertCreated()
            ->assertJsonPath('item.priceMinor', 1200)
            ->assertJsonPath('item.currency', 'JPY')
            ->assertJsonPath('item.currencyDecimals', 0)
            ->assertJsonPath('item.options.0.values.1.priceDeltaMinor', 150);
    }

    public function test_input_is_validated_server_side(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $base = $this->base($listing);

        $cases = [
            'currency' => ['currency' => 'XYZ'],
            'stock' => ['stock' => -1],
            'name' => ['name' => str_repeat('a', 121)],
            'type' => ['type' => 'subscription'],
            'durationMinutes' => ['type' => 'service'],
            'options.0.values' => ['options' => [['name' => 'Size', 'selection' => 'single', 'values' => []]]],
            'options.0.selection' => ['options' => [['name' => 'Size', 'selection' => 'some', 'values' => [['name' => 'S']]]]],
            'options.0.values.0.priceDeltaMinor' => ['options' => [[
                'name' => 'Size', 'selection' => 'single', 'values' => [['name' => 'S', 'priceDeltaMinor' => -50]],
            ]]],
        ];
        foreach ($cases as $field => $overrides) {
            $this->actingAs($owner)->postJson($base, $this->item($overrides))
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        // A product has no duration; a service has a duration and no stock.
        $this->actingAs($owner)->postJson($base, $this->item(['durationMinutes' => 30]))
            ->assertStatus(422)->assertJsonValidationErrors('durationMinutes');
        $this->actingAs($owner)->postJson($base, $this->item(['type' => 'service', 'durationMinutes' => 45, 'stock' => 3]))
            ->assertStatus(422)->assertJsonValidationErrors('stock');

        $this->assertSame(0, CatalogItem::query()->count());

        $this->actingAs($owner)->postJson($base, $this->item(['type' => 'service', 'name' => 'Haircut', 'durationMinutes' => 45]))
            ->assertCreated()
            ->assertJsonPath('item.type', 'service')
            ->assertJsonPath('item.durationMinutes', 45)
            ->assertJsonPath('item.stock', null);
        $this->actingAs($owner)->postJson($base, $this->item(['stock' => 0]))
            ->assertCreated()
            ->assertJsonPath('item.stock', 0)
            ->assertJsonPath('item.soldOut', true);
    }

    // ---- Currency rule -------------------------------------------------

    public function test_one_currency_per_business(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $base = $this->base($listing);

        $first = $this->createItem($owner, $listing, ['currency' => 'EUR']);
        $this->actingAs($owner)->getJson($base)->assertOk()->assertJsonPath('currency', 'EUR');

        // A second item in another currency is refused.
        $this->actingAs($owner)->postJson($base, $this->item(['currency' => 'USD']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('currency');

        // The only item may switch currency.
        $this->actingAs($owner)->putJson("{$base}/{$first}", ['currency' => 'GBP'])
            ->assertOk()
            ->assertJsonPath('item.currency', 'GBP');

        // Once there are two, neither may leave the shared currency.
        $second = $this->createItem($owner, $listing, ['currency' => 'GBP']);
        $this->actingAs($owner)->putJson("{$base}/{$second}", ['currency' => 'USD'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('currency');

        // Deleted items do not count: an emptied catalog may start again in a new currency.
        $this->actingAs($owner)->deleteJson("{$base}/{$first}")->assertOk();
        $this->actingAs($owner)->deleteJson("{$base}/{$second}")->assertOk();
        $this->createItem($owner, $listing, ['currency' => 'JPY', 'priceMinor' => 500]);
        $this->actingAs($owner)->getJson($base)->assertOk()->assertJsonPath('currency', 'JPY');
    }

    public function test_currencies_of_different_businesses_are_independent(): void
    {
        $owner = User::factory()->create();
        $a = $this->listing($owner);
        $b = $this->listing($owner);

        $this->createItem($owner, $a, ['currency' => 'USD']);
        $this->createItem($owner, $b, ['currency' => 'ILS']);

        $this->assertSame(2, CatalogItem::query()->count());
    }

    // ---- Public read ---------------------------------------------------

    public function test_public_read_shows_only_available_items_of_approved_businesses(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $base = $this->base($listing);

        $visible = $this->createItem($owner, $listing, ['name' => 'Visible', 'stock' => 4]);
        $hidden = $this->createItem($owner, $listing, ['name' => 'Hidden']);
        $deleted = $this->createItem($owner, $listing, ['name' => 'Deleted']);
        $this->actingAs($owner)->postJson("{$base}/{$hidden}/availability", ['available' => false])
            ->assertOk()
            ->assertJsonPath('item.available', false);
        $this->actingAs($owner)->deleteJson("{$base}/{$deleted}")->assertOk();

        // Guests may read it, by slug or by id.
        $this->app['auth']->forgetGuards();
        foreach ([$listing->slug, (string) $listing->id] as $key) {
            $response = $this->getJson("/api/businesses/{$key}/catalog")->assertOk();
            $this->assertSame([$visible], array_column($response->json('items'), 'id'));
            $response->assertJsonPath('currency', 'USD')
                ->assertJsonPath('items.0.priceMinor', 1250)
                ->assertJsonPath('items.0.soldOut', false)
                ->assertJsonMissingPath('items.0.stock')
                ->assertJsonMissingPath('items.0.available');
        }

        // The owner's own list still has the unavailable item, not the deleted one.
        $ownerIds = array_column($this->actingAs($owner)->getJson($base)->json('items'), 'id');
        $this->assertSame([$visible, $hidden], $ownerIds);
    }

    public function test_public_read_hides_businesses_that_are_not_approved(): void
    {
        $owner = User::factory()->create();

        foreach ([
            BusinessListingStatus::DRAFT,
            BusinessListingStatus::PENDING_REVIEW,
            BusinessListingStatus::REJECTED,
            BusinessListingStatus::UNPUBLISHED,
        ] as $status) {
            $listing = $this->listing($owner, $status);
            // The owner can build the catalog before approval.
            $this->createItem($owner, $listing);

            $this->getJson("/api/businesses/{$listing->slug}/catalog")->assertNotFound();
            $this->getJson("/api/businesses/{$listing->id}/catalog")->assertNotFound();
        }

        $this->getJson('/api/businesses/no-such-shop/catalog')->assertNotFound();
    }

    // ---- Soft delete, reorder, options ---------------------------------

    public function test_delete_is_soft_and_the_item_is_gone_for_every_route(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $base = $this->base($listing);
        $id = $this->createItem($owner, $listing);

        $this->actingAs($owner)->deleteJson("{$base}/{$id}")->assertOk()->assertJsonPath('ok', true);

        $this->assertSoftDeleted('catalog_items', ['id' => $id]);
        $this->assertSame(1250, CatalogItem::withTrashed()->findOrFail($id)->price_minor);
        $this->actingAs($owner)->getJson($base)->assertOk()->assertJsonCount(0, 'items');
        $this->actingAs($owner)->putJson("{$base}/{$id}", ['priceMinor' => 5])->assertNotFound();
        $this->actingAs($owner)->deleteJson("{$base}/{$id}")->assertNotFound();
    }

    public function test_deleting_an_item_whose_business_is_already_gone_does_not_fail(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $item = CatalogItem::query()->findOrFail($this->createItem($owner, $listing));

        // The business went (its owner deleted it) after the item was loaded.
        BusinessListing::query()->whereKey($listing->id)->delete();

        app(CatalogService::class)->delete($item);

        $this->assertNull(BusinessListing::query()->find($listing->id));
    }

    public function test_reorder_needs_every_live_item_exactly_once(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $base = $this->base($listing);
        $a = $this->createItem($owner, $listing, ['name' => 'A']);
        $b = $this->createItem($owner, $listing, ['name' => 'B']);
        $c = $this->createItem($owner, $listing, ['name' => 'C']);
        $foreign = $this->createItem($other = User::factory()->create(), $this->listing($other));

        foreach ([[$a, $b], [$a, $b, $c, $foreign], [$a, $a, $b, $c]] as $bad) {
            $this->actingAs($owner)->postJson("{$base}/reorder", ['ids' => $bad])->assertStatus(422);
        }

        $response = $this->actingAs($owner)->postJson("{$base}/reorder", ['ids' => [$c, $a, $b]])->assertOk();
        $this->assertSame([$c, $a, $b], array_column($response->json('items'), 'id'));

        // A new item goes to the end.
        $d = $this->createItem($owner, $listing, ['name' => 'D']);
        $this->assertSame([$c, $a, $b, $d], array_column($this->actingAs($owner)->getJson($base)->json('items'), 'id'));
    }

    public function test_option_ids_survive_an_edit_and_cannot_be_borrowed(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $base = $this->base($listing);

        $created = $this->actingAs($owner)->postJson($base, $this->item(['options' => [[
            'name' => 'Size',
            'selection' => 'single',
            'required' => true,
            'values' => [['name' => 'Small'], ['name' => 'Large', 'priceDeltaMinor' => 300]],
        ], [
            'name' => 'Extras',
            'selection' => 'multi',
            'values' => [['name' => 'Olives', 'priceDeltaMinor' => 75]],
        ]]]))->assertCreated();
        $itemId = $created->json('item.id');
        $sizeId = $created->json('item.options.0.id');
        $largeId = $created->json('item.options.0.values.1.id');
        $olivesId = $created->json('item.options.1.values.0.id');

        // Rename Large, drop Small and the Extras group.
        $updated = $this->actingAs($owner)->putJson("{$base}/{$itemId}", ['options' => [[
            'id' => $sizeId,
            'name' => 'Size',
            'selection' => 'single',
            'required' => true,
            'values' => [['id' => $largeId, 'name' => 'XL', 'priceDeltaMinor' => 400]],
        ]]])->assertOk();
        $updated->assertJsonCount(1, 'item.options')
            ->assertJsonPath('item.options.0.id', $sizeId)
            ->assertJsonPath('item.options.0.values.0.id', $largeId)
            ->assertJsonPath('item.options.0.values.0.name', 'XL')
            ->assertJsonPath('item.options.0.values.0.priceDeltaMinor', 400);
        $this->assertDatabaseMissing('catalog_option_values', ['id' => $olivesId]);

        // An option id from another item is refused.
        $otherId = $this->createItem($owner, $listing, ['name' => 'Other']);
        $this->actingAs($owner)->putJson("{$base}/{$otherId}", ['options' => [[
            'id' => $sizeId,
            'name' => 'Stolen',
            'selection' => 'single',
            'values' => [['name' => 'x']],
        ]]])->assertStatus(422)->assertJsonValidationErrors('options.0.id');
        $this->assertDatabaseHas('catalog_option_groups', ['id' => $sizeId, 'catalog_item_id' => $itemId, 'name' => 'Size']);
    }

    public function test_photo_upload_replaces_the_old_file_and_listing_delete_removes_them(): void
    {
        Storage::fake('public');
        $owner = User::factory()->create();
        $listing = $this->listing($owner, BusinessListingStatus::DRAFT);
        $base = $this->base($listing);
        $id = $this->createItem($owner, $listing);

        $this->actingAs($owner)->postJson("{$base}/{$id}/photo", ['photo' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])
            ->assertStatus(422);

        $this->actingAs($owner)->postJson("{$base}/{$id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg', 20, 20)])->assertOk();
        $first = CatalogItem::query()->findOrFail($id)->photo_path;
        $this->actingAs($owner)->postJson("{$base}/{$id}/photo", ['photo' => UploadedFile::fake()->image('b.png', 20, 20)])
            ->assertOk()
            ->assertJsonPath('item.photoUrl', fn ($url) => is_string($url) && $url !== '');
        $second = CatalogItem::query()->findOrFail($id)->photo_path;

        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        // Soft delete keeps the photo (orders may show it); deleting the listing removes it.
        $this->actingAs($owner)->deleteJson("{$base}/{$id}")->assertOk();
        Storage::disk('public')->assertExists($second);
        $this->actingAs($owner)->deleteJson("/api/businesses/mine/{$listing->id}")->assertOk();
        Storage::disk('public')->assertMissing($second);
        $this->assertSame(0, CatalogItem::withTrashed()->count());
    }
}
