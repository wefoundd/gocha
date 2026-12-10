<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\User;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Google Places policy: only place_id may be stored, so Places photos are never
 * downloaded or used as a listing logo/cover (PLAN decision 5, 1A-20 follow-up).
 */
class GooglePhotosNotImportedTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_fetches_no_photos_and_old_import_paths_are_ignored_on_save(): void
    {
        config(['gocha.google_places_api_key' => 'test-key']);
        Storage::fake('public');

        Http::fake([
            'maps.googleapis.com/maps/api/place/details/*' => Http::response([
                'status' => 'OK',
                'result' => [
                    'name' => 'Acme Pizza',
                    'formatted_address' => '1 Main St, Springfield',
                    'website' => 'https://acme.pizza',
                    'types' => ['restaurant'],
                    'url' => 'https://maps.google.com/?cid=1',
                    // Even if Google sends photo references back, none are fetched.
                    'photos' => [['photo_reference' => 'ref-1'], ['photo_reference' => 'ref-2']],
                ],
            ]),
            'maps.googleapis.com/maps/api/place/photo*' => Http::response('google-bytes', 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $user = User::factory()->create();

        $import = $this->actingAs($user)->postJson('/api/businesses/import-google', [
            'url' => 'https://www.google.com/maps/place/Acme+Pizza/?query_place_id=ChIJacme123',
        ])->assertOk()->json('import');

        // Text fields still prefill the form.
        $this->assertSame('Acme Pizza', $import['name']);
        $this->assertSame('https://acme.pizza', $import['website']);
        $this->assertSame('restaurant', $import['category']);
        foreach (['logoPhotoUrl', 'logoPhotoPath', 'coverPhotoUrl', 'coverPhotoPath'] as $key) {
            $this->assertArrayNotHasKey($key, $import);
        }
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/place/photo')
            || str_contains((string) ($request['fields'] ?? ''), 'photos'));
        $this->assertSame([], Storage::disk('public')->allFiles());

        // An older app build still sends business-imports/ paths left over from before.
        Storage::disk('public')->put('business-imports/old-logo.jpg', 'google-logo');
        Storage::disk('public')->put('business-imports/old-cover.jpg', 'google-cover');

        $listing = $this->actingAs($user)->postJson('/api/businesses', [
            'name' => 'Acme Pizza',
            'submit' => false,
            'logo_import_path' => 'business-imports/old-logo.jpg',
            'cover_import_path' => 'business-imports/old-cover.jpg',
        ])->assertCreated()->json('listing');

        $this->assertNull($listing['logoPhotoUrl']);
        $this->assertNull($listing['coverPhotoUrl']);

        $this->actingAs($user)->postJson("/api/businesses/mine/{$listing['id']}/draft", [
            'name' => 'Acme Pizza',
            'logo_import_path' => 'business-imports/old-logo.jpg',
        ])->assertOk()->assertJsonPath('listing.logoPhotoUrl', null);

        $this->assertSame([], Storage::disk('public')->allFiles('business-logos'));
        $this->assertSame([], Storage::disk('public')->allFiles('business-covers'));
    }

    public function test_purge_command_clears_google_copies_keeps_uploads_and_deletes_imports(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $user = User::factory()->create();

        $disk->put('business-imports/a-logo.jpg', 'google-logo-bytes');
        $disk->put('business-imports/a-cover.jpg', 'google-cover-bytes');
        $disk->put('business-imports/orphan-logo.jpg', 'never-saved');

        // Copied from Google by an older build (same bytes as the import file).
        $googleListing = $this->listing($user, 'from-google', [
            'logo_photo_path' => 'business-logos/1-aaaaaaaa.jpg',
            'cover_photo_path' => 'business-covers/1-bbbbbbbb.jpg',
        ]);
        $disk->put('business-logos/1-aaaaaaaa.jpg', 'google-logo-bytes');
        $disk->put('business-covers/1-bbbbbbbb.jpg', 'google-cover-bytes');

        // Uploaded by the owner: must be kept.
        $uploadListing = $this->listing($user, 'owner-upload', [
            'logo_photo_path' => 'business-logos/2-cccccccc.png',
        ]);
        $disk->put('business-logos/2-cccccccc.png', 'owner-upload-bytes');

        $this->artisan('gocha:purge-google-import-photos', ['--dry-run' => true])->assertSuccessful();
        $this->assertTrue($disk->exists('business-logos/1-aaaaaaaa.jpg'));
        $this->assertCount(3, $disk->allFiles('business-imports'));

        $this->artisan('gocha:purge-google-import-photos')
            ->expectsOutput('listing_photos_cleared=2')
            ->expectsOutput('import_files_deleted=3')
            ->assertSuccessful();

        $googleListing->refresh();
        $this->assertNull($googleListing->logo_photo_path);
        $this->assertNull($googleListing->cover_photo_path);
        $this->assertFalse($disk->exists('business-logos/1-aaaaaaaa.jpg'));
        $this->assertFalse($disk->exists('business-covers/1-bbbbbbbb.jpg'));

        $this->assertSame('business-logos/2-cccccccc.png', $uploadListing->refresh()->logo_photo_path);
        $this->assertTrue($disk->exists('business-logos/2-cccccccc.png'));

        $this->assertSame([], $disk->allFiles('business-imports'));
    }

    /**
     * @param  array<string, string>  $photos
     */
    private function listing(User $user, string $slug, array $photos): BusinessListing
    {
        $listing = BusinessListing::query()->create([
            'owner_user_id' => $user->id,
            'submitted_by_user_id' => $user->id,
            'slug' => $slug,
            'name' => $slug,
            'status' => BusinessListingStatus::APPROVED,
        ]);
        $listing->forceFill($photos)->save();

        return $listing;
    }
}
