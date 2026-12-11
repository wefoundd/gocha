<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\User;
use App\Rules\SniffedUpload;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stored XSS through SVG (docs/ops/security-hotfix-svg.md). Laravel's `image`
 * rule accepts SVG; a file stored as uploaded under /storage on app.gocha.ai
 * and opened directly runs its script on the app's origin. Every upload path
 * must refuse SVG, HTML and XML, also when the name says .png or .jpg.
 */
class SvgUploadRefusedTest extends TestCase
{
    use RefreshDatabase;

    private const SVG = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
        .'<script>fetch("/api/me")</script><rect width="10" height="10"/></svg>';

    private const HTML = '<!DOCTYPE html><html><body><script>fetch("/api/me")</script></body></html>';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('private');
    }

    /** @return array<string, array{string, string}> name => [file name, content] */
    private static function payloads(): array
    {
        return [
            'svg' => ['evil.svg', self::SVG],
            'svg named png' => ['avatar.png', self::SVG],
            'svg named jpg, no xml prolog' => ['photo.jpg', substr(self::SVG, strlen('<?xml version="1.0"?>'))],
            'html named jpg' => ['photo.jpg', self::HTML],
        ];
    }

    /**
     * Sends each bad payload and checks it is refused and nothing was written.
     *
     * @param  callable(UploadedFile): TestResponse  $send
     */
    private function assertRefused(callable $send, ?string $field): void
    {
        foreach (self::payloads() as $label => [$name, $content]) {
            $response = $send(UploadedFile::fake()->createWithContent($name, $content));
            $response->assertStatus(422);
            if ($field !== null) {
                $response->assertJsonValidationErrors($field);
            }
            $this->assertSame([], Storage::disk('public')->allFiles(), "public disk written for: {$label}");
            $this->assertSame([], Storage::disk('private')->allFiles(), "private disk written for: {$label}");
        }
    }

    private function listing(User $owner, string $status = BusinessListingStatus::DRAFT): BusinessListing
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

    private function upload(User $user, string $url, array $data): TestResponse
    {
        return $this->actingAs($user)->post($url, $data, ['Accept' => 'application/json']);
    }

    // ---- Public disk: served as-is from /storage on app.gocha.ai -----------

    public function test_profile_card_photo_refuses_svg(): void
    {
        $user = User::factory()->create(['username' => 'alice']);
        $cardId = $this->actingAs($user)->postJson('/api/profile-cards', [
            'type' => 'professional',
            'visibility' => 'private',
            'headline' => 'Lead',
            'body' => ['company' => 'Gocha'],
        ])->assertCreated()->json('card.id');
        Storage::fake('public');

        $this->assertRefused(fn ($file) => $this->upload($user, "/api/profile-cards/{$cardId}/photo", ['photo' => $file]), 'photo');

        // A real photo still works.
        $this->upload($user, "/api/profile-cards/{$cardId}/photo", ['photo' => UploadedFile::fake()->image('me.png', 20, 20)])->assertOk();
        $this->assertStringEndsWith('.png', Storage::disk('public')->allFiles()[0]);
    }

    public function test_avatar_refuses_svg(): void
    {
        $user = User::factory()->create();

        $this->assertRefused(fn ($file) => $this->upload($user, '/api/profile/avatar', ['avatar' => $file]), 'avatar');

        $this->upload($user, '/api/profile/avatar', ['avatar' => UploadedFile::fake()->image('me.jpg', 20, 20)])->assertOk();
    }

    public function test_status_media_refuses_svg_on_create_and_update(): void
    {
        $user = User::factory()->create();

        $this->assertRefused(fn ($file) => $this->upload($user, '/api/statuses/media', ['type' => 'image', 'media' => $file]), 'media');

        $statusId = $this->actingAs($user)->postJson('/api/statuses', ['text' => 'Hello'])->assertCreated()->json('item.id');
        $this->assertRefused(fn ($file) => $this->upload($user, "/api/statuses/{$statusId}", ['type' => 'image', 'media' => $file]), 'media');
    }

    public function test_business_cover_and_logo_refuse_svg(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);

        $this->assertRefused(fn ($file) => $this->upload($owner, "/api/businesses/mine/{$listing->id}/cover", ['cover' => $file]), 'cover');
        $this->assertRefused(fn ($file) => $this->upload($owner, "/api/businesses/mine/{$listing->id}/logo", ['logo' => $file]), 'logo');
    }

    public function test_catalog_photo_refuses_svg(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner, BusinessListingStatus::APPROVED);
        $itemId = $this->actingAs($owner)->postJson("/api/businesses/mine/{$listing->id}/catalog", [
            'name' => 'Margherita',
            'priceMinor' => 1250,
            'currency' => 'USD',
        ])->assertCreated()->json('item.id');

        $this->assertRefused(fn ($file) => $this->upload($owner, "/api/businesses/mine/{$listing->id}/catalog/{$itemId}/photo", ['photo' => $file]), 'photo');
    }

    public function test_business_gallery_photo_refuses_svg(): void
    {
        // Re-encoded to JPEG by BusinessPhotoProcessor; SVG never decodes.
        $owner = User::factory()->create();
        $listing = $this->listing($owner, BusinessListingStatus::APPROVED);

        $this->assertRefused(fn ($file) => $this->upload($owner, "/api/businesses/mine/{$listing->id}/photos", [
            'photo' => $file,
            'rightsConfirmed' => true,
        ]), null);
    }

    // ---- Private disk: signed URLs, but refused the same way ------------------

    public function test_chat_image_and_offer_image_refuse_svg(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $directId = $this->actingAs($alice)->postJson('/api/conversations', ['participantUserId' => $bob->id])->json('conversation.id');
        $groupId = $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Giveaways',
            'participantUserIds' => [$bob->id],
        ])->json('conversation.id');

        $this->assertRefused(fn ($file) => $this->upload($alice, "/api/conversations/{$directId}/messages", [
            'type' => 'image',
            'image' => $file,
        ]), 'image');

        $this->assertRefused(fn ($file) => $this->upload($alice, "/api/conversations/{$groupId}/messages", [
            'type' => 'offer',
            'title' => 'Chair',
            'image' => $file,
        ]), 'image');
    }

    public function test_verification_documents_refuse_svg(): void
    {
        $user = User::factory()->create();
        $this->assertRefused(fn ($file) => $this->upload($user, '/api/verifications/user', ['document' => $file]), 'document');

        $listing = $this->listing($user, BusinessListingStatus::APPROVED);
        $this->assertRefused(fn ($file) => $this->upload($user, "/api/verifications/business/{$listing->id}", ['document' => $file]), 'document');
    }

    public function test_ai_draft_upload_refuses_svg(): void
    {
        // 3-05: magic bytes and libmagic must agree; photos are re-encoded; private disk.
        config(['gocha.business_extraction.enabled' => true]);
        $owner = User::factory()->aiEnabled()->create();
        $listing = $this->listing($owner);

        $this->assertRefused(fn ($file) => $this->upload($owner, "/api/businesses/mine/{$listing->id}/ai-draft/uploads", ['file' => $file]), 'file');
    }

    public function test_chat_file_refuses_svg_and_html(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $directId = $this->actingAs($alice)->postJson('/api/conversations', ['participantUserId' => $bob->id])->json('conversation.id');

        foreach ([['x.svg', self::SVG], ['x.html', self::HTML], ['x.png', self::SVG], ['x.txt', self::HTML]] as [$name, $content]) {
            $response = $this->upload($alice, "/api/conversations/{$directId}/messages", [
                'type' => 'file',
                'file' => UploadedFile::fake()->createWithContent($name, $content),
            ]);
            // .txt holding HTML is plain text by content and is stored as .txt
            // (served text/plain, as an attachment); the other three are refused.
            if ($name === 'x.txt') {
                $response->assertCreated();
                $this->assertStringEndsWith('.txt', Storage::disk('private')->allFiles()[0]);

                continue;
            }
            $response->assertStatus(422)->assertJsonPath('code', 'UNSUPPORTED_FILE_TYPE');
        }
    }

    // ---- The rule itself ------------------------------------------------

    public function test_signature_check(): void
    {
        $this->assertNull(SniffedUpload::family(self::SVG));
        $this->assertNull(SniffedUpload::family(self::HTML));
        $this->assertNull(SniffedUpload::family('<svg xmlns="http://www.w3.org/2000/svg"/>'));
        $this->assertSame('png', SniffedUpload::family("\x89PNG\r\n\x1A\n\0\0\0\rIHDR"));
        $this->assertSame('jpeg', SniffedUpload::family("\xFF\xD8\xFF\xE0\0\x10JFIF\0\x01"));
        $this->assertSame('gif', SniffedUpload::family('GIF89a'.str_repeat("\0", 10)));
        $this->assertSame('webp', SniffedUpload::family('RIFF'."\0\0\0\0".'WEBPVP8 '));
        $this->assertSame('heic', SniffedUpload::family("\0\0\0\x18ftypheic\0\0\0\0"));
        $this->assertNull(SniffedUpload::family("\0\0\0\x18ftypisom\0\0\0\0"));
    }
}
