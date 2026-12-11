<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\User;
use App\Models\VerificationSubmission;
use App\Services\Media\PrivateMedia;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Deleting one business listing removes its verification documents, not only
 * their rows (account deletion already did; a single listing did not).
 */
class BusinessListingDeleteFilesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('private');
    }

    private function listing(User $owner): BusinessListing
    {
        return BusinessListing::query()->create([
            'owner_user_id' => $owner->id,
            'submitted_by_user_id' => $owner->id,
            'slug' => 'biz-'.Str::random(8),
            'name' => 'Luigi',
            'status' => BusinessListingStatus::DRAFT,
        ]);
    }

    private function document(User $owner, BusinessListing $listing, bool $legacy = false): string
    {
        $media = app(PrivateMedia::class);
        $path = 'verification/business/'.Str::random(12).'.pdf';
        ($legacy ? $media->legacyDisk() : $media->disk())->put($path, '%PDF-1.4 test');

        VerificationSubmission::query()->create([
            'user_id' => $owner->id,
            'business_listing_id' => $listing->id,
            'type' => 'business',
            'document_path' => $path,
            'status' => 'pending',
        ]);

        return $path;
    }

    public function test_deleting_a_listing_removes_its_verification_documents_only(): void
    {
        $media = app(PrivateMedia::class);
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $kept = $this->listing($owner);

        $private = $this->document($owner, $listing);
        $legacy = $this->document($owner, $listing, legacy: true);
        $other = $this->document($owner, $kept);

        $this->actingAs($owner)->deleteJson('/api/businesses/mine/'.$listing->id)->assertOk();

        $media->disk()->assertMissing($private);
        $media->legacyDisk()->assertMissing($legacy);
        $media->disk()->assertExists($other);
        $this->assertSame(0, VerificationSubmission::query()->where('business_listing_id', $listing->id)->count());
        $this->assertSame(1, VerificationSubmission::query()->where('business_listing_id', $kept->id)->count());
    }
}
