<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\User;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Google Places policy: only place_id may be stored. Gocha must not fetch,
 * store or return Google reviews (PLAN 1A-20).
 */
class GoogleReviewsNotStoredTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_save_and_sync_never_store_or_return_google_reviews(): void
    {
        config(['gocha.google_places_api_key' => 'test-key']);

        Http::fake([
            'maps.googleapis.com/maps/api/place/details/*' => Http::response([
                'status' => 'OK',
                'result' => [
                    'name' => 'Acme Pizza',
                    'formatted_address' => '1 Main St, Springfield',
                    'types' => ['restaurant'],
                    'url' => 'https://maps.google.com/?cid=1',
                    // Even if Google sends reviews back, they must not be kept.
                    'reviews' => [['author_name' => 'A', 'rating' => 5, 'text' => 'Great']],
                ],
            ]),
        ]);

        $user = User::factory()->create();

        $import = $this->actingAs($user)->postJson('/api/businesses/import-google', [
            'url' => 'https://www.google.com/maps/place/Acme+Pizza/?query_place_id=ChIJacme123',
        ])->assertOk()->json('import');

        $this->assertSame('ChIJacme123', $import['googlePlaceId']);
        $this->assertArrayNotHasKey('reviews', $import);
        $this->assertArrayNotHasKey('googleReviews', $import);

        $listingId = $this->actingAs($user)->postJson('/api/businesses', [
            'name' => $import['name'],
            'address' => $import['address'],
            'google_place_id' => $import['googlePlaceId'],
            'google_business_url' => $import['googleBusinessUrl'],
            'submit' => false,
        ])->assertCreated()->json('listing.id');

        // The shipped app's "Pull Google reviews" button still gets a valid, empty answer.
        $this->actingAs($user)->postJson("/api/businesses/mine/{$listingId}/sync-reviews")
            ->assertOk()
            ->assertJsonPath('reviews', [])
            ->assertJsonPath('syncedAt', null)
            ->assertJsonPath('listing.googleReviews', [])
            ->assertJsonPath('listing.googlePlaceId', 'ChIJacme123');

        Http::assertNotSent(fn (HttpRequest $request) => str_contains((string) ($request['fields'] ?? ''), 'reviews'));

        $row = DB::table('business_listings')->where('id', $listingId)->first();
        $this->assertNull($row->google_reviews);
        $this->assertNull($row->google_reviews_synced_at);
        $this->assertSame('ChIJacme123', $row->google_place_id);
    }

    public function test_api_returns_no_reviews_and_migration_clears_legacy_rows(): void
    {
        $user = User::factory()->create();
        $listing = BusinessListing::query()->create([
            'owner_user_id' => $user->id,
            'submitted_by_user_id' => $user->id,
            'slug' => 'legacy-cafe',
            'name' => 'Legacy Cafe',
            'google_place_id' => 'ChIJlegacy',
            'status' => BusinessListingStatus::APPROVED,
        ]);

        // Simulate a row written by an older build that cached reviews.
        DB::table('business_listings')->where('id', $listing->id)->update([
            'google_reviews' => json_encode([['author' => 'B', 'rating' => 4, 'text' => 'Nice']]),
            'google_reviews_synced_at' => now(),
        ]);

        $this->getJson('/api/businesses/legacy-cafe')
            ->assertOk()
            ->assertJsonPath('listing.googleReviews', [])
            ->assertJsonPath('listing.googleReviewsSyncedAt', null);

        $this->actingAs($user)->getJson('/api/businesses/mine')
            ->assertOk()
            ->assertJsonPath('listings.0.googleReviews', []);

        $migration = require database_path('migrations/2026_12_10_120000_clear_stored_google_reviews.php');
        $migration->up();

        $row = DB::table('business_listings')->where('id', $listing->id)->first();
        $this->assertNull($row->google_reviews);
        $this->assertNull($row->google_reviews_synced_at);
        $this->assertSame('ChIJlegacy', $row->google_place_id);
    }
}
