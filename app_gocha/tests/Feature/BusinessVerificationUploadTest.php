<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\User;
use App\Models\VerificationSubmission;
use App\Support\BusinessListingStatus;
use App\Support\VerificationStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 3-03: business verification documents (photo or PDF), owner only, private disk. */
class BusinessVerificationUploadTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('private');
    }

    public function test_owner_uploads_a_pdf_to_the_private_disk_without_a_link(): void
    {
        [$owner, $listing] = $this->listing();

        $response = $this->actingAs($owner)->post("/api/verifications/business/{$listing->id}", [
            'document' => UploadedFile::fake()->createWithContent('licence.pdf', self::PDF),
        ])->assertCreated()
            ->assertJsonPath('submission.status', VerificationStatus::PENDING)
            ->assertJsonPath('submission.businessListingId', $listing->id)
            ->assertJsonPath('submission.documentUrl', null);

        $submission = VerificationSubmission::query()->findOrFail($response->json('submission.id'));
        $this->assertStringStartsWith('verification/business/', $submission->document_path);
        $this->assertStringEndsWith('.pdf', $submission->document_path);
        Storage::disk('private')->assertExists($submission->document_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(VerificationStatus::PENDING, $listing->fresh()->verification_status);

        $this->actingAs($owner)->getJson('/api/verifications/mine')
            ->assertOk()
            ->assertJsonPath('submissions.0.id', $submission->id)
            ->assertJsonPath('submissions.0.documentUrl', null);

        // No signed link, no file: not for the owner, not for anyone else.
        $this->app['auth']->forgetGuards();
        $this->get("/api/media/verification/{$submission->id}")->assertForbidden();
        $this->actingAs($owner)->get("/api/media/verification/{$submission->id}")->assertForbidden();
    }

    public function test_photos_are_accepted(): void
    {
        [$owner, $listing] = $this->listing();

        $this->actingAs($owner)->post("/api/verifications/business/{$listing->id}", [
            'document' => UploadedFile::fake()->image('licence.jpg', 40, 40),
        ])->assertCreated();
    }

    public function test_someone_else_cannot_upload_or_see_the_document(): void
    {
        [$owner, $listing] = $this->listing();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->post("/api/verifications/business/{$listing->id}", [
            'document' => UploadedFile::fake()->createWithContent('licence.pdf', self::PDF),
        ])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame(0, VerificationSubmission::query()->count());

        $this->actingAs($owner)->post("/api/verifications/business/{$listing->id}", [
            'document' => UploadedFile::fake()->createWithContent('licence.pdf', self::PDF),
        ])->assertCreated();

        $this->actingAs($stranger)->getJson('/api/verifications/mine')
            ->assertOk()
            ->assertJsonCount(0, 'submissions');
        $this->actingAs($stranger)->getJson('/api/admin/verifications')->assertForbidden();
    }

    public function test_requires_sign_in(): void
    {
        [, $listing] = $this->listing();

        $this->postJson("/api/verifications/business/{$listing->id}")->assertUnauthorized();
    }

    public function test_file_type_comes_from_content_not_the_name(): void
    {
        [$owner, $listing] = $this->listing();

        foreach ([
            'licence.pdf' => '<html><script>alert(1)</script></html>',
            'licence.jpg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'licence.png' => "MZ\x90\x00binary",
        ] as $name => $content) {
            $this->actingAs($owner)->post("/api/verifications/business/{$listing->id}", [
                'document' => $this->realUpload($name, $content),
            ], ['Accept' => 'application/json'])->assertStatus(422);
        }

        // A real PDF named .jpg is stored as what it is.
        $path = $this->actingAs($owner)->post("/api/verifications/business/{$listing->id}", [
            'document' => $this->realUpload('scan.jpg', self::PDF),
        ], ['Accept' => 'application/json'])->assertCreated()->json('submission.id');
        $stored = VerificationSubmission::query()->findOrFail($path)->document_path;
        $this->assertStringEndsWith('.pdf', $stored);
    }

    /** An upload whose type is read from its bytes (fake files take it from the name). */
    private function realUpload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    public function test_one_review_at_a_time_and_reupload_after_rejection(): void
    {
        [$owner, $listing] = $this->listing();
        $admin = User::factory()->create(['is_admin' => true]);
        $upload = fn () => $this->actingAs($owner)->post("/api/verifications/business/{$listing->id}", [
            'document' => UploadedFile::fake()->createWithContent('licence.pdf', self::PDF),
        ], ['Accept' => 'application/json']);

        $firstId = $upload()->assertCreated()->json('submission.id');
        $upload()->assertStatus(409)->assertJsonPath('code', 'VERIFICATION_PENDING');

        $this->actingAs($admin)->postJson("/api/admin/verifications/{$firstId}/reject", ['reason' => 'Blurry'])
            ->assertOk();
        $this->assertSame(VerificationStatus::REJECTED, $listing->fresh()->verification_status);

        $secondId = $upload()->assertCreated()->json('submission.id');
        $this->assertSame(VerificationStatus::PENDING, $listing->fresh()->verification_status);

        $this->actingAs($admin)->postJson("/api/admin/verifications/{$secondId}/approve")->assertOk();
        $upload()->assertStatus(409)->assertJsonPath('code', 'ALREADY_VERIFIED');
        $this->assertSame(2, VerificationSubmission::query()->count());
    }

    /** @return array{0: User, 1: BusinessListing} */
    private function listing(): array
    {
        $owner = User::factory()->create();
        $listing = BusinessListing::query()->create([
            'owner_user_id' => $owner->id,
            'submitted_by_user_id' => $owner->id,
            'slug' => 'acme-'.str()->random(6),
            'name' => 'Acme',
            'status' => BusinessListingStatus::DRAFT,
        ]);

        return [$owner, $listing];
    }
}
