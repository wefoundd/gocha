<?php

namespace Tests\Feature;

use App\Models\BusinessDraft;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\User;
use App\Services\Business\Extraction\BusinessDraftService;
use App\Services\Business\Extraction\DraftValidator;
use App\Support\BusinessDraftStatus;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Unit\BusinessDraftValidatorTest;

/**
 * The approve route of the AI draft (3-06): owner only, one call approves
 * everything and the draft is gone afterwards, refusals come back per field
 * and per item, all at once, and nothing is written.
 */
class BusinessDraftApplyRouteTest extends TestCase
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

    private function draft(BusinessListing $listing): BusinessDraft
    {
        $answer = BusinessDraftValidatorTest::answer(['items' => [
            BusinessDraftValidatorTest::item(),
            BusinessDraftValidatorTest::item(['name' => 'Truffle special', 'price' => null]),
            BusinessDraftValidatorTest::item(['name' => 'Cooking class', 'type' => 'service', 'price' => '40', 'durationMinutes' => null]),
        ]]);
        $part = (new DraftValidator)->validate($answer, DraftValidator::SOURCE_WEBSITE);

        return BusinessDraft::query()->create([
            'business_listing_id' => $listing->id,
            'status' => BusinessDraftStatus::DONE,
            'result' => app(BusinessDraftService::class)->merge($part, null),
        ]);
    }

    private function url(BusinessListing $listing, BusinessDraft $draft): string
    {
        return "/api/businesses/mine/{$listing->id}/ai-draft/{$draft->id}/apply";
    }

    public function test_the_owner_approves_everything_in_one_call_and_it_is_one_shot(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);

        $body = [
            'fields' => ['category', 'description', 'address'],
            'items' => ['i1', 'i2', 'i3'],
            'edits' => [
                'fields' => ['description' => 'Owner wording', 'address' => 'Via Roma 1, 00100 Rome, Italy'],
                'items' => ['i2' => ['priceMinor' => 1800], 'i3' => ['durationMinutes' => 90]],
            ],
            'googlePlaceId' => 'ChIJ123',
        ];

        $this->actingAs($owner)->postJson($this->url($listing, $draft), $body)
            ->assertOk()
            ->assertJsonPath('listing.id', $listing->id)
            ->assertJsonPath('listing.status', BusinessListingStatus::DRAFT)
            ->assertJsonPath('businessDraft.draft.profile.description.status', 'applied')
            ->assertJsonPath('businessDraft.draft.profile.description.edited', true)
            ->assertJsonPath('businessDraft.draft.items.1.status', 'applied')
            ->assertJsonCount(3, 'items')
            ->assertJsonPath('items.1.priceMinor', 1800);

        $listing->refresh();
        $this->assertSame('restaurant', $listing->category);
        $this->assertSame('Owner wording', $listing->description);
        $this->assertSame('Via Roma 1, 00100 Rome, Italy', $listing->address);
        $this->assertSame('ChIJ123', $listing->google_place_id);
        // Nothing is public: the listing stays a draft until the owner submits and an admin approves.
        $this->assertSame(BusinessListingStatus::DRAFT, $listing->status);
        $this->assertSame(3, CatalogItem::query()->count());
        $this->assertNull($draft->fresh());

        // A second tap finds no draft and adds nothing.
        $this->actingAs($owner)->postJson($this->url($listing, $draft), $body)->assertNotFound();
        $this->assertSame(3, CatalogItem::query()->count());
    }

    public function test_only_the_owner_may_approve(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $stranger = User::factory()->aiEnabled()->create();
        $admin = User::factory()->aiEnabled()->create(['is_admin' => true]);
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);
        $body = ['fields' => ['category'], 'items' => ['i1']];

        $this->postJson($this->url($listing, $draft), $body)->assertUnauthorized();
        $this->actingAs($stranger)->postJson($this->url($listing, $draft), $body)->assertForbidden();
        $this->actingAs($admin)->postJson($this->url($listing, $draft), $body)->assertForbidden();

        // The stranger's own listing does not open another owner's draft.
        $own = $this->listing($stranger);
        $this->actingAs($stranger)->postJson($this->url($own, $draft), $body)->assertNotFound();

        $this->assertNull($listing->fresh()->category);
        $this->assertSame(0, CatalogItem::query()->count());
        $this->assertNotNull($draft->fresh());
    }

    public function test_refusals_come_back_per_field_and_per_item_together_and_nothing_is_written(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);
        $draft = $this->draft($listing);

        $response = $this->actingAs($owner)->postJson($this->url($listing, $draft), [
            'fields' => ['category', 'email', 'address'],
            'items' => ['i1', 'i2'],
            'edits' => [
                'fields' => ['email' => 'not an email'],
                'items' => ['i1' => ['name' => str_repeat('x', 121)]],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');

        $errors = $response->json('errors');
        foreach (['fields.email', 'googlePlaceId', 'items.i1.name', 'items.i2.priceMinor'] as $key) {
            $this->assertArrayHasKey($key, $errors, 'Errors: '.json_encode(array_keys($errors)));
        }
        $this->assertArrayNotHasKey('fields.category', $errors);

        // All or nothing: the valid category was not written either, and the draft stays for a retry.
        $this->assertNull($listing->fresh()->category);
        $this->assertSame(0, CatalogItem::query()->count());
        $this->assertNotNull($draft->fresh());
    }

    public function test_a_live_listing_keeps_its_profile_but_still_reports_item_problems(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner, BusinessListingStatus::APPROVED);
        $draft = $this->draft($listing);

        $this->actingAs($owner)->postJson($this->url($listing, $draft), [
            'fields' => ['category'],
            'items' => ['i2'],
        ])->assertStatus(422)->assertJsonValidationErrors(['listing', 'items.i2.priceMinor']);
    }

    public function test_meta_tells_the_apps_whether_ai_setup_is_offered(): void
    {
        config(['gocha.business_extraction.enabled' => false, 'gocha.website_reader.enabled' => false]);
        $this->getJson('/api/meta')
            ->assertOk()
            ->assertJsonPath('businessAi.extraction', false)
            ->assertJsonPath('businessAi.websiteReader', false);

        config(['gocha.business_extraction.enabled' => true, 'gocha.website_reader.enabled' => true]);
        $this->getJson('/api/meta')
            ->assertJsonPath('businessAi.extraction', true)
            ->assertJsonPath('businessAi.websiteReader', true);
    }
}
