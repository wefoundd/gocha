<?php

namespace Tests\Feature;

use App\Models\BusinessDraft;
use App\Models\BusinessDraftUpload;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\User;
use App\Services\Business\CatalogService;
use App\Services\Business\Extraction\BusinessDraftApplier;
use App\Services\Business\Extraction\BusinessDraftService;
use App\Services\Business\Extraction\DraftValidator;
use App\Support\BusinessDraftStatus;
use App\Support\BusinessListingStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Unit\BusinessDraftValidatorTest;

/**
 * Approving an AI draft (3-05 service for 3-06): owner only, only what was
 * approved, every value checked again, catalog rules kept, all or nothing.
 */
class BusinessDraftApplyTest extends TestCase
{
    use RefreshDatabase;

    private function listing(User $owner, string $status = BusinessListingStatus::DRAFT): BusinessListing
    {
        return BusinessListing::query()->create([
            'owner_user_id' => $owner->id,
            'submitted_by_user_id' => $owner->id,
            'slug' => 'biz-'.Str::random(8),
            'name' => 'Luigi',
            'status' => $status,
        ]);
    }

    /**
     * A finished draft built the way the pipeline builds it.
     *
     * @param  array<string, mixed>  $answer
     */
    private function draft(BusinessListing $listing, array $answer = []): BusinessDraft
    {
        $answer = $answer ?: BusinessDraftValidatorTest::answer(['items' => [
            BusinessDraftValidatorTest::item(),
            BusinessDraftValidatorTest::item(['name' => 'Calzone', 'price' => '11.00', 'options' => [
                ['name' => 'Size', 'selection' => 'single', 'required' => true, 'values' => [
                    ['name' => 'Regular', 'priceDelta' => null], ['name' => 'Large', 'priceDelta' => '2.50'],
                ]],
            ]]),
            BusinessDraftValidatorTest::item(['name' => 'Truffle special', 'price' => null]),
            BusinessDraftValidatorTest::item(['name' => 'Cooking class', 'type' => 'service', 'price' => '40', 'durationMinutes' => null]),
        ]]);
        $part = (new DraftValidator)->validate($answer, DraftValidator::SOURCE_WEBSITE);
        $result = app(BusinessDraftService::class)->merge($part, null);

        return BusinessDraft::query()->create([
            'business_listing_id' => $listing->id,
            'status' => BusinessDraftStatus::DONE,
            'result' => $result,
        ]);
    }

    private function applier(): BusinessDraftApplier
    {
        return app(BusinessDraftApplier::class);
    }

    public function test_only_the_approved_fields_and_items_are_written(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);

        $out = $this->applier()->apply($owner, $draft, [
            'fields' => ['category', 'phone', 'openingHours'],
            'items' => ['i2'],
        ]);

        $listing->refresh();
        $this->assertSame('restaurant', $listing->category);
        $this->assertSame('+39 06 1234 5678', $listing->phone);
        $this->assertSame([['day' => 'mon', 'opens' => '12:00', 'closes' => '23:00']], $listing->opening_hours);
        // Not approved: left alone.
        $this->assertNull($listing->description);
        $this->assertNull($listing->email);
        $this->assertNull($listing->address);

        $this->assertCount(1, $out['items']);
        $item = CatalogItem::query()->with('optionGroups.values')->sole();
        $this->assertSame('Calzone', $item->name);
        $this->assertSame(1100, $item->price_minor);
        $this->assertSame('EUR', $item->currency);
        $this->assertSame([0, 250], $item->optionGroups->first()->values->pluck('price_delta_minor')->map(fn ($v) => (int) $v)->all());

        // The returned draft carries the final state; the stored one is deleted (retention).
        $result = $out['draft']->result;
        $this->assertSame('applied', $result['profile']['category']['status']);
        $this->assertSame('ai_draft', $result['profile']['description']['status']);
        $this->assertSame($item->id, $result['items'][1]['catalogItemId']);
        $this->assertSame('ai_draft', $result['items'][0]['status']);
        $this->assertNotNull($out['draft']->applied_at);
        $this->assertNull($draft->fresh());
    }

    public function test_only_the_owner_can_apply(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $admin = User::factory()->aiEnabled()->create(['is_admin' => true]);
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);

        try {
            $this->applier()->apply($admin, $draft, ['fields' => ['category'], 'items' => ['i1']]);
            $this->fail('A non-owner applied a draft.');
        } catch (AuthorizationException) {
        }

        $this->assertNull($listing->fresh()->category);
        $this->assertSame(0, CatalogItem::query()->count());
    }

    public function test_an_item_is_added_once_and_a_failure_rolls_everything_back(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);

        // i3 has no price: refused, and the approved category with it is not written.
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['fields' => ['category'], 'items' => ['i2', 'i3']]), 'items.i3.priceMinor');
        $this->assertNull($listing->fresh()->category);
        $this->assertSame(0, CatalogItem::query()->count());

        // A service without a duration is refused by the catalog rules; a refusal keeps the draft.
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i4']]), 'items.i4.durationMinutes');
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i99']]), 'items.i99');
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, []), 'approval');
        $this->assertNotNull($draft->fresh());

        // The owner's edits fix both.
        $this->applier()->apply($owner, $draft, ['items' => ['i1', 'i3', 'i4'], 'edits' => ['items' => [
            'i3' => ['priceMinor' => 1800],
            'i4' => ['durationMinutes' => 90],
        ]]]);
        $this->assertSame(3, CatalogItem::query()->count());
        $this->assertSame(90, CatalogItem::query()->where('name', 'Cooking class')->value('duration_minutes'));

        // Applied once: the draft is gone, so a second tap adds nothing.
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i1']]), 'draft');
        $this->assertSame(3, CatalogItem::query()->count());
    }

    public function test_owner_edits_are_checked_like_typed_input(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);

        foreach ([
            [['priceMinor' => -1], 'items.i1.priceMinor'],
            [['priceMinor' => 12.5], 'items.i1.priceMinor'],
            [['priceMinor' => '12.50'], 'items.i1.priceMinor'],
            [['currency' => 'BTC'], 'items.i1.currency'],
            [['name' => str_repeat('x', 121)], 'items.i1.name'],
        ] as [$edit, $key]) {
            $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i1'], 'edits' => ['items' => ['i1' => $edit]]]), $key);
        }
        foreach ([
            [['category' => 'admin'], 'fields.category'],
            [['email' => 'not an email'], 'fields.email'],
            [['phone' => '12'], 'fields.phone'],
            [['openingHours' => [['day' => 'mon', 'opens' => '9am', 'closes' => '5pm']]], 'fields.openingHours'],
        ] as [$edit, $key]) {
            $field = array_key_first($edit);
            $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['fields' => [$field], 'edits' => ['fields' => $edit]]), $key);
        }
        // Unknown field names are refused, not ignored.
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['fields' => ['status']]), 'fields.0');
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['fields' => ['verification_status']]), 'fields.0');

        $this->assertSame(0, CatalogItem::query()->count());
        $this->assertNull($listing->fresh()->category);

        $this->applier()->apply($owner, $draft, ['fields' => ['category'], 'edits' => ['fields' => ['category' => 'cafe']]]);
        $this->assertSame('cafe', $listing->fresh()->category);
    }

    public function test_the_one_currency_rule_of_the_catalog_holds(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        app(CatalogService::class)->create($listing, ['name' => 'Existing', 'priceMinor' => 100, 'currency' => 'USD']);
        $draft = $this->draft($listing);

        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i1', 'i2']]), 'items.i1.currency');
        $this->assertSame(1, CatalogItem::query()->count());
    }

    public function test_an_item_read_in_another_currency_is_refused_not_converted(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        $sizes = [['name' => 'Size', 'selection' => 'single', 'required' => true, 'values' => [['name' => 'Regular', 'priceDeltaMinor' => 0], ['name' => 'Large', 'priceDeltaMinor' => 200]]]];
        $draft = BusinessDraft::query()->create([
            'business_listing_id' => $listing->id,
            'status' => BusinessDraftStatus::DONE,
            'result' => [
                'version' => 1,
                'profile' => [],
                'currency' => ['value' => 'USD', 'status' => 'ai_draft', 'source' => 'upload'],
                'items' => [
                    ['key' => 'i1', 'type' => 'product', 'name' => 'Gyoza', 'priceMinor' => 600, 'currency' => 'JPY', 'options' => [], 'catalogItemId' => null],
                    ['key' => 'i2', 'type' => 'product', 'name' => 'Ramen', 'priceMinor' => null, 'currency' => null, 'options' => $sizes, 'catalogItemId' => null],
                    ['key' => 'i3', 'type' => 'product', 'name' => 'Udon', 'priceMinor' => null, 'currency' => 'JPY', 'options' => $sizes, 'catalogItemId' => null],
                ],
                'dropped' => 0,
            ],
        ]);

        // Never read as dollars: 600 yen is not $6.00, a 200 yen surcharge is not $2.00.
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i1']]), 'items.i1.currency');
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i2'], 'edits' => ['items' => ['i2' => ['priceMinor' => 900]]]]), 'items.i2.currency');
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i3'], 'edits' => ['items' => ['i3' => ['priceMinor' => 900]]]]), 'items.i3.currency');
        // Switching the item to another currency does not help while it keeps the draft's surcharges.
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i3'], 'edits' => ['items' => ['i3' => ['priceMinor' => 900, 'currency' => 'EUR']]]]), 'items.i3.currency');
        $this->assertSame(0, CatalogItem::query()->count());

        // The owner typing every amount again is fine.
        $this->applier()->apply($owner, $draft, ['items' => ['i1', 'i3'], 'edits' => ['items' => [
            'i1' => ['priceMinor' => 450],
            'i3' => ['priceMinor' => 900, 'options' => [['name' => 'Size', 'selection' => 'single', 'values' => [['name' => 'Regular', 'priceDeltaMinor' => 0], ['name' => 'Large', 'priceDeltaMinor' => 150]]]]],
        ]]]);
        $this->assertSame(['USD', 'USD'], CatalogItem::query()->orderBy('id')->pluck('currency')->all());
        $this->assertSame([450, 900], CatalogItem::query()->orderBy('id')->pluck('price_minor')->map(fn ($v) => (int) $v)->all());
    }

    public function test_applying_deletes_the_draft_and_its_uploads(): void
    {
        Storage::fake('private');
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        $used = BusinessDraftUpload::query()->create(['business_listing_id' => $listing->id, 'uploaded_by_user_id' => $owner->id, 'path' => 'business-drafts/'.$listing->id.'/used.jpg', 'mime' => 'image/jpeg', 'bytes' => 3, 'pages' => 1]);
        $other = BusinessDraftUpload::query()->create(['business_listing_id' => $listing->id, 'uploaded_by_user_id' => $owner->id, 'path' => 'business-drafts/'.$listing->id.'/other.jpg', 'mime' => 'image/jpeg', 'bytes' => 3, 'pages' => 1]);
        Storage::disk('private')->put($used->path, 'abc');
        Storage::disk('private')->put($other->path, 'abc');
        $draft = $this->draft($listing);
        $draft->forceFill(['upload_ids' => [$used->id]])->save();

        // A refused apply keeps everything.
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i3']]), 'items.i3.priceMinor');
        $this->assertNotNull($draft->fresh());
        Storage::disk('private')->assertExists($used->path);

        $this->applier()->apply($owner, $draft, ['items' => ['i1']]);

        $this->assertNull($draft->fresh());
        $this->assertNull($used->fresh());
        Storage::disk('private')->assertMissing($used->path);
        // Files the draft was not made from stay.
        $this->assertNotNull($other->fresh());
        Storage::disk('private')->assertExists($other->path);
    }

    public function test_the_item_cap_of_the_catalog_holds(): void
    {
        config(['catalog.limits.max_items' => 2]);
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);

        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i1', 'i2', 'i4'], 'edits' => ['items' => ['i4' => ['durationMinutes' => 60]]]]), 'items.i4.catalog');
        $this->assertSame(0, CatalogItem::query()->count());
    }

    public function test_profile_fields_follow_the_listing_edit_rules(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $live = $this->listing($owner, BusinessListingStatus::APPROVED);
        $draft = $this->draft($live);

        // A live listing is not edited in place; its catalog still is.
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['fields' => ['category']]), 'listing');
        $this->applier()->apply($owner, $draft, ['items' => ['i1']]);
        $this->assertSame(1, CatalogItem::query()->count());

        // An address needs the Google suggestion the owner picked.
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);
        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['fields' => ['address']]), 'googlePlaceId');
        $this->applier()->apply($owner, $draft, ['fields' => ['address'], 'googlePlaceId' => 'ChIJ123']);
        $this->assertSame('Via Roma 1, Rome', $listing->fresh()->address);
        $this->assertSame('ChIJ123', $listing->fresh()->google_place_id);
    }

    public function test_a_draft_that_is_not_done_cannot_be_applied(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);
        $draft->forceFill(['status' => BusinessDraftStatus::FAILED])->save();

        $this->assertValidationFails(fn () => $this->applier()->apply($owner, $draft, ['items' => ['i1']]), 'draft');
    }

    private function assertValidationFails(callable $call, string $key): void
    {
        try {
            $call();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors(), 'Errors: '.json_encode(array_keys($e->errors())));

            return;
        }
        $this->fail("Expected a validation error on {$key}.");
    }
}
