<?php

namespace Tests\Feature;

use App\Jobs\Business\ImportBusinessPhoto;
use App\Jobs\Business\ReadBusinessWebsite;
use App\Models\BusinessListing;
use App\Models\BusinessPhoto;
use App\Models\BusinessWebsiteRead;
use App\Models\User;
use App\Services\Business\BusinessPhotoProcessor;
use App\Services\WebsiteReader\HostResolver;
use App\Services\WebsiteReader\SafeFetcher;
use App\Support\BusinessListingStatus;
use App\Support\BusinessPhotoStatus;
use App\Support\WebsiteReadStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeWebsite;
use Tests\TestCase;

/**
 * Business photos (3-07): owner only, the rights statement, Google photo
 * hosts refused, website images only through SafeFetcher (image mode), files
 * re-encoded without EXIF, count limit, order, cover and file cleanup.
 * The fake internet replaces DNS and HTTP: nothing here touches the network.
 */
class BusinessPhotoTest extends TestCase
{
    use RefreshDatabase;

    private FakeWebsite $web;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        // Website imports run on the website reader's switch, off by default.
        config(['gocha.website_reader.enabled' => true]);

        $this->web = new FakeWebsite;
        $this->app->instance(HostResolver::class, $this->web);
        $this->app->bind(SafeFetcher::class, fn () => new SafeFetcher($this->web, $this->web));
    }

    // ---------------------------------------------------------------- helpers

    private function listing(User $owner, string $status = BusinessListingStatus::APPROVED): BusinessListing
    {
        return BusinessListing::query()->create([
            'owner_user_id' => $owner->id,
            'submitted_by_user_id' => $owner->id,
            'slug' => 'biz-'.Str::random(8),
            'name' => 'Luigi',
            'status' => $status,
        ]);
    }

    private function base(BusinessListing $listing): string
    {
        return '/api/businesses/mine/'.$listing->id.'/photos';
    }

    /** A real JPEG made with GD, optionally with an EXIF block (camera, orientation, GPS). */
    private function jpeg(int $width = 400, int $height = 300, ?int $orientation = null): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);

        if ($orientation === null) {
            return $jpeg;
        }

        return substr($jpeg, 0, 2).$this->exifSegment($orientation).substr($jpeg, 2);
    }

    /** APP1 "Exif" with IFD0 {Make, Orientation, GPS pointer} and a GPS IFD {GPSLatitudeRef = N}. */
    private function exifSegment(int $orientation): string
    {
        $make = "GochaTestCam\0";
        $ifd0 = 8;
        $ifd0Size = 2 + 3 * 12 + 4;
        $gps = $ifd0 + $ifd0Size;
        $gpsSize = 2 + 1 * 12 + 4;
        $makeAt = $gps + $gpsSize;

        $tiff = 'II'.pack('v', 42).pack('V', $ifd0);
        $tiff .= pack('v', 3);
        $tiff .= pack('vvVV', 0x010F, 2, strlen($make), $makeAt);
        $tiff .= pack('vvV', 0x0112, 3, 1).pack('vv', $orientation, 0);
        $tiff .= pack('vvVV', 0x8825, 4, 1, $gps);
        $tiff .= pack('V', 0);
        $tiff .= pack('v', 1);
        $tiff .= pack('vvV', 0x0001, 2, 2).'N'."\0\0\0";
        $tiff .= pack('V', 0);
        $tiff .= $make;

        $body = "Exif\0\0".$tiff;

        return "\xFF\xE1".pack('n', strlen($body) + 2).$body;
    }

    private function upload(User $owner, BusinessListing $listing, ?string $bytes = null, mixed $rights = true, string $name = 'shop.jpg')
    {
        $file = UploadedFile::fake()->createWithContent($name, $bytes ?? $this->jpeg());
        $data = ['photo' => $file];
        if ($rights !== null) {
            $data['rightsConfirmed'] = $rights;
        }

        return $this->actingAs($owner)->post($this->base($listing), $data, ['Accept' => 'application/json']);
    }

    /** A finished website read whose result lists these image URLs. */
    private function websiteRead(BusinessListing $listing, array $urls): BusinessWebsiteRead
    {
        return BusinessWebsiteRead::query()->create([
            'business_listing_id' => $listing->id,
            'requested_by_user_id' => $listing->owner_user_id,
            'url' => 'https://luigi.example.org/',
            'final_url' => 'https://luigi.example.org/',
            'status' => WebsiteReadStatus::DONE,
            'pages_fetched' => 1,
            'result' => [
                'version' => 1,
                'images' => array_map(static fn (string $url) => ['url' => $url, 'alt' => 'Shop', 'source' => 'img', 'sameSite' => true], $urls),
            ],
            'finished_at' => now(),
        ]);
    }

    private function import(User $owner, BusinessListing $listing, array $urls, mixed $rights = true)
    {
        $body = ['urls' => $urls];
        if ($rights !== null) {
            $body['rightsConfirmed'] = $rights;
        }

        return $this->actingAs($owner)->postJson($this->base($listing).'/import', $body);
    }

    // ------------------------------------------------------------------ tests

    public function test_only_the_owner_can_manage_photos(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->upload($owner, $listing)->assertCreated();
        $photo = BusinessPhoto::query()->firstOrFail();

        $stranger = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        foreach ([$stranger, $admin] as $other) {
            $this->actingAs($other)->getJson($this->base($listing))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            $this->actingAs($other)->getJson($this->base($listing).'/website-candidates')->assertForbidden();
            $this->upload($other, $listing)->assertForbidden();
            $this->import($other, $listing, ['https://luigi.example.org/a.jpg'])->assertForbidden();
            $this->actingAs($other)->postJson($this->base($listing).'/reorder', ['ids' => [$photo->id]])->assertForbidden();
            $this->actingAs($other)->postJson($this->base($listing).'/'.$photo->id.'/cover')->assertForbidden();
            $this->actingAs($other)->deleteJson($this->base($listing).'/'.$photo->id)->assertForbidden();
        }

        // A photo of another listing, even one the caller owns, is not found under this one.
        $otherListing = $this->listing($stranger);
        $this->actingAs($stranger)->deleteJson($this->base($otherListing).'/'.$photo->id)->assertNotFound();
        $this->actingAs($stranger)->postJson($this->base($otherListing).'/'.$photo->id.'/cover')->assertNotFound();

        $this->assertSame(1, BusinessPhoto::query()->count());
        Storage::disk('public')->assertExists($photo->path);
    }

    public function test_nothing_is_saved_without_the_rights_statement(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->websiteRead($listing, ['https://luigi.example.org/a.jpg']);
        $this->web->host('luigi.example.org', '93.184.216.34')
            ->page('https://luigi.example.org/a.jpg', $this->jpeg(), 200, ['Content-Type' => 'image/jpeg']);

        foreach ([null, false, '0', ''] as $rights) {
            $this->upload($owner, $listing, null, $rights)
                ->assertStatus(422)
                ->assertJsonPath('code', 'RIGHTS_STATEMENT_REQUIRED');
            $this->import($owner, $listing, ['https://luigi.example.org/a.jpg'], $rights)
                ->assertStatus(422)
                ->assertJsonPath('code', 'RIGHTS_STATEMENT_REQUIRED');
        }

        $this->assertSame(0, BusinessPhoto::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], $this->web->requested, 'No website image is fetched without the statement.');

        // With it: saved, and the row says who ticked it, when and which wording.
        $this->freezeTime();
        $this->upload($owner, $listing, null, '1')
            ->assertCreated()
            ->assertJsonPath('photo.rightsConfirmedByUserId', $owner->id)
            ->assertJsonPath('photo.rightsConfirmedAt', now()->toIso8601String());
        $this->import($owner, $listing, ['https://luigi.example.org/a.jpg'], true)->assertStatus(202);

        $rows = BusinessPhoto::query()->orderBy('id')->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame($owner->id, $row->rights_confirmed_by_user_id);
            $this->assertSame(now()->timestamp, $row->rights_confirmed_at->timestamp);
            $this->assertSame(config('gocha.business_photos.rights_statement'), $row->rights_statement);
        }
    }

    public function test_upload_is_re_encoded_without_exif_or_gps_and_turned_upright(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        // 400 x 300 stored sideways; orientation 6 means "turn 90 degrees clockwise to view".
        $original = $this->jpeg(400, 300, 6);
        $this->assertStringContainsString('GochaTestCam', $original);
        $this->assertSame(6, BusinessPhotoProcessor::exifOrientation($original));

        $this->upload($owner, $listing, $original)
            ->assertCreated()
            ->assertJsonPath('photo.width', 300)
            ->assertJsonPath('photo.height', 400)
            ->assertJsonPath('photo.status', 'ready')
            ->assertJsonPath('photo.isCover', true);

        $photo = BusinessPhoto::query()->firstOrFail();
        $this->assertMatchesRegularExpression('#^business-photos/'.$listing->id.'/[A-Za-z0-9]+\.jpg$#', $photo->path);
        $stored = Storage::disk('public')->get($photo->path);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertStringNotContainsString('GochaTestCam', $stored);
        $this->assertSame(1, BusinessPhotoProcessor::exifOrientation($stored));
        $this->assertSame([300, 400, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($stored), 0, 3));

        // Big photos are scaled to the longest-side cap; PNG with transparency becomes JPEG.
        config(['gocha.business_photos.max_edge' => 256]);
        $png = imagecreatetruecolor(1000, 500);
        imagesavealpha($png, true);
        imagefill($png, 0, 0, (int) imagecolorallocatealpha($png, 0, 0, 0, 127));
        ob_start();
        imagepng($png);
        $pngBytes = (string) ob_get_clean();
        $this->upload($owner, $listing, $pngBytes, true, 'logo.png')
            ->assertCreated()
            ->assertJsonPath('photo.width', 256)
            ->assertJsonPath('photo.height', 128);
        $second = BusinessPhoto::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring(Storage::disk('public')->get($second->path))[2]);
    }

    public function test_uploads_are_checked_by_content_and_size(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);

        // A name and a type that lie do not help.
        $this->upload($owner, $listing, '<?php echo "hi";', true, 'shop.jpg')
            ->assertStatus(422)->assertJsonPath('code', 'UNSUPPORTED_IMAGE');
        $this->upload($owner, $listing, '<svg xmlns="http://www.w3.org/2000/svg" width="500" height="500"/>', true, 'shop.svg')
            ->assertStatus(422)->assertJsonPath('code', 'UNSUPPORTED_IMAGE');
        // Too small to be a photo (icons, spacer pixels).
        $this->upload($owner, $listing, $this->jpeg(40, 40))
            ->assertStatus(422)->assertJsonPath('code', 'IMAGE_TOO_SMALL');
        // A PNG header that claims 50,000 x 50,000 pixels is refused before decoding.
        $bomb = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 50000, 50000)."\x08\x02\x00\x00\x00".pack('N', 0);
        $this->upload($owner, $listing, $bomb, true, 'bomb.png')
            ->assertStatus(422)->assertJsonPath('code', 'IMAGE_TOO_LARGE');
        // Over the upload size cap.
        config(['gocha.business_photos.max_upload_kb' => 1]);
        $this->upload($owner, $listing, $this->jpeg(400, 300).str_repeat("\0", 2048))
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');

        $this->assertSame(0, BusinessPhoto::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_number_of_photos_is_limited_and_pending_imports_count(): void
    {
        config(['gocha.business_photos.max_photos' => 3]);
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->upload($owner, $listing)->assertCreated();
        $this->upload($owner, $listing)->assertCreated();

        $this->websiteRead($listing, ['https://luigi.example.org/a.jpg', 'https://luigi.example.org/b.jpg']);
        Queue::fake();
        $this->import($owner, $listing, ['https://luigi.example.org/a.jpg', 'https://luigi.example.org/b.jpg'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PHOTO_LIMIT_REACHED')
            ->assertJsonPath('remaining', 1);
        $this->import($owner, $listing, ['https://luigi.example.org/a.jpg'])->assertStatus(202);

        // The pending import holds the last place.
        $this->upload($owner, $listing)->assertStatus(422)->assertJsonPath('code', 'PHOTO_LIMIT_REACHED');
        $this->assertSame(3, BusinessPhoto::query()->count());
        $this->assertCount(2, Storage::disk('public')->allFiles());
    }

    public function test_reorder_and_cover(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $ids = [];
        foreach (range(1, 3) as $n) {
            $ids[] = $this->upload($owner, $listing)->assertCreated()->json('photo.id');
        }
        [$a, $b, $c] = $ids;
        // The first photo became the cover because the listing had none.
        $this->assertTrue(BusinessPhoto::query()->findOrFail($a)->is_cover);

        $this->actingAs($owner)->postJson($this->base($listing).'/reorder', ['ids' => [$c, $a, $b]])
            ->assertOk()
            ->assertJsonPath('photos.0.id', $c)
            ->assertJsonPath('photos.2.id', $b);
        // Every photo exactly once, or nothing changes.
        $this->actingAs($owner)->postJson($this->base($listing).'/reorder', ['ids' => [$c, $a]])
            ->assertStatus(422)->assertJsonPath('code', 'PHOTO_ORDER_MISMATCH');

        $this->actingAs($owner)->postJson($this->base($listing).'/'.$b.'/cover')->assertOk();
        $this->assertSame([$b], BusinessPhoto::query()->where('is_cover', true)->pluck('id')->all());

        // The public page shows the gallery in the owner's order and the cover.
        $coverPath = BusinessPhoto::query()->findOrFail($b)->path;
        $this->getJson('/api/businesses/'.$listing->slug)
            ->assertOk()
            ->assertJsonPath('listing.photos.0.id', $c)
            ->assertJsonPath('listing.photos.2.id', $b)
            ->assertJsonPath('listing.photos.2.isCover', true)
            ->assertJsonPath('listing.coverPhotoUrl', Storage::disk('public')->url($coverPath))
            ->assertJsonMissingPath('listing.photos.0.sourceUrl')
            ->assertJsonMissingPath('listing.photos.0.rightsConfirmedByUserId');
        $this->getJson('/api/businesses')->assertJsonPath('listings.0.coverPhotoUrl', Storage::disk('public')->url($coverPath));

        // Deleting the cover hands it to the first remaining photo.
        $this->actingAs($owner)->deleteJson($this->base($listing).'/'.$b)->assertOk();
        $this->assertSame([$c], BusinessPhoto::query()->where('is_cover', true)->pluck('id')->all());

        // A new single cover upload (the older listing form) wins over the gallery cover.
        $listing->forceFill(['status' => BusinessListingStatus::DRAFT])->save();
        $this->actingAs($owner)->post('/api/businesses/mine/'.$listing->id.'/cover', [
            'cover' => UploadedFile::fake()->image('cover.jpg', 300, 100),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(0, BusinessPhoto::query()->where('is_cover', true)->count());
        $this->assertStringContainsString('business-covers/', (string) $listing->fresh()->coverPhotoUrl());
    }

    public function test_delete_removes_the_files(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $first = $this->upload($owner, $listing)->assertCreated()->json('photo.id');
        $this->upload($owner, $listing)->assertCreated();
        $paths = BusinessPhoto::query()->orderBy('id')->pluck('path')->all();

        $this->actingAs($owner)->deleteJson($this->base($listing).'/'.$first)->assertOk()->assertJsonCount(1, 'photos');
        Storage::disk('public')->assertMissing($paths[0]);
        Storage::disk('public')->assertExists($paths[1]);

        // Deleting the listing removes every photo file.
        $this->actingAs($owner)->deleteJson('/api/businesses/mine/'.$listing->id)->assertOk();
        Storage::disk('public')->assertMissing($paths[1]);
        $this->assertSame(0, BusinessPhoto::query()->count());

        // And so does deleting the account.
        $second = $this->listing($owner);
        $this->upload($owner, $second)->assertCreated();
        $path = BusinessPhoto::query()->firstOrFail()->path;
        $this->actingAs($owner)->postJson('/api/account/delete', ['confirm' => 'DELETE'])->assertOk();
        Storage::disk('public')->assertMissing($path);
    }

    public function test_google_hosted_images_are_refused(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $google = [
            'https://lh3.googleusercontent.com/p/AF1QipN=s1600',
            'https://lh5.ggpht.com/abc.jpg',
            'https://maps.googleapis.com/maps/api/place/photo?photoreference=x',
            'https://www.google.com/maps/photo.jpg',
            'https://maps.gstatic.com/tactile/pane/x.png',
        ];
        $this->websiteRead($listing, [...$google, 'https://luigi.example.org/shop.jpg', 'https://storage.googleapis.com/luigi/own.jpg']);

        $candidates = $this->actingAs($owner)->getJson($this->base($listing).'/website-candidates')->assertOk()->json('candidates');
        $byUrl = collect($candidates)->keyBy('url');
        foreach ($google as $url) {
            $this->assertFalse($byUrl[$url]['allowed'], $url);
            $this->assertSame('google_hosted', $byUrl[$url]['blockedReason']);
        }
        $this->assertTrue($byUrl['https://luigi.example.org/shop.jpg']['allowed']);
        $this->assertTrue($byUrl['https://storage.googleapis.com/luigi/own.jpg']['allowed']);

        foreach ($google as $url) {
            $this->import($owner, $listing, ['https://luigi.example.org/shop.jpg', $url])
                ->assertStatus(422)
                ->assertJsonPath('code', 'GOOGLE_PHOTO_NOT_ALLOWED')
                ->assertJsonPath('urls', [$url]);
        }
        // Not even when it was never a candidate.
        $this->import($owner, $listing, ['https://lh6.googleusercontent.com/other.jpg'])
            ->assertStatus(422)->assertJsonPath('code', 'GOOGLE_PHOTO_NOT_ALLOWED');

        $this->assertSame(0, BusinessPhoto::query()->count());
        $this->assertSame([], $this->web->requested);
        $this->assertSame([], $this->web->lookups);
    }

    public function test_a_website_image_that_redirects_to_google_is_refused_without_fetching_it(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->websiteRead($listing, ['https://luigi.example.org/hero.jpg']);
        $this->web->host('luigi.example.org', '93.184.216.34')
            ->host('lh3.googleusercontent.com', '142.250.0.1')
            ->redirect('https://luigi.example.org/hero.jpg', 'https://lh3.googleusercontent.com/p/x=s1600')
            ->page('https://lh3.googleusercontent.com/p/x=s1600', $this->jpeg(), 200, ['Content-Type' => 'image/jpeg']);

        $this->import($owner, $listing, ['https://luigi.example.org/hero.jpg'])->assertStatus(202);

        $photo = BusinessPhoto::query()->firstOrFail();
        $this->assertSame(BusinessPhotoStatus::FAILED, $photo->status);
        $this->assertSame('google_hosted', $photo->reason);
        $this->assertSame(['https://luigi.example.org/hero.jpg'], $this->web->requested);
        $this->assertNull($photo->path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_import_downloads_only_through_safe_fetcher(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $urls = [
            'https://luigi.example.org/shop.jpg',     // public: imported
            'https://intranet.example.org/a.jpg',     // resolves to a private address
            'https://cdn.example.org/b.jpg',          // redirects to loopback
            'https://mixed.example.org/c.jpg',        // one public and one internal answer
        ];
        $this->websiteRead($listing, $urls);
        $this->web->host('luigi.example.org', '93.184.216.34')
            ->host('intranet.example.org', '10.0.0.5')
            ->host('cdn.example.org', '93.184.216.35')
            ->host('mixed.example.org', ['93.184.216.36', '127.0.0.1'])
            ->page('https://luigi.example.org/shop.jpg', $this->jpeg(), 200, ['Content-Type' => 'image/jpeg'])
            ->page('https://intranet.example.org/a.jpg', $this->jpeg(), 200, ['Content-Type' => 'image/jpeg'])
            ->redirect('https://cdn.example.org/b.jpg', 'http://127.0.0.1/admin.jpg')
            ->page('http://127.0.0.1/admin.jpg', $this->jpeg(), 200, ['Content-Type' => 'image/jpeg'])
            ->page('https://mixed.example.org/c.jpg', $this->jpeg(), 200, ['Content-Type' => 'image/jpeg']);

        $this->import($owner, $listing, $urls)->assertStatus(202)->assertJsonCount(4, 'photos');

        $rows = BusinessPhoto::query()->orderBy('id')->get()->keyBy('source_url');
        $this->assertSame(BusinessPhotoStatus::READY, $rows[$urls[0]]->status);
        Storage::disk('public')->assertExists($rows[$urls[0]]->path);
        $this->assertSame('address_blocked', $rows[$urls[1]]->reason);
        $this->assertSame('address_blocked', $rows[$urls[2]]->reason);
        $this->assertSame('address_blocked', $rows[$urls[3]]->reason);
        foreach ([1, 2, 3] as $i) {
            $this->assertSame(BusinessPhotoStatus::FAILED, $rows[$urls[$i]]->status);
            $this->assertNull($rows[$urls[$i]]->path);
        }

        // Only public addresses were ever requested, and the connection was pinned.
        $this->assertSame(['https://luigi.example.org/shop.jpg', 'https://cdn.example.org/b.jpg'], $this->web->requested);
        $this->assertSame('luigi.example.org:443:93.184.216.34', $this->web->pinFor('https://luigi.example.org/shop.jpg'));
        $this->assertSame(false, $this->web->options[0]['allow_redirects']);
        $this->assertSame('', $this->web->options[0]['proxy']);
        $this->assertCount(1, Storage::disk('public')->allFiles());

        // The server only fetches images the read found: no address typed in by the owner.
        $this->import($owner, $listing, ['https://elsewhere.example.org/x.jpg'])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_A_WEBSITE_IMAGE');
        // Importing the same image again is a no-op.
        $this->import($owner, $listing, [$urls[0]])->assertStatus(202);
        $this->assertSame(4, BusinessPhoto::query()->count());
    }

    public function test_import_needs_a_website_read_and_the_reader_switch(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->import($owner, $listing, ['https://luigi.example.org/a.jpg'])
            ->assertStatus(409)->assertJsonPath('code', 'NO_WEBSITE_IMAGES');

        $this->websiteRead($listing, ['https://luigi.example.org/a.jpg']);
        config(['gocha.website_reader.enabled' => false]);
        $this->import($owner, $listing, ['https://luigi.example.org/a.jpg'])
            ->assertStatus(503)->assertJsonPath('code', 'UNAVAILABLE');
        $this->assertSame(0, BusinessPhoto::query()->count());
    }

    public function test_import_is_queued_on_the_website_reader_queue_with_the_id_only(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->websiteRead($listing, ['https://luigi.example.org/a.jpg']);

        $this->import($owner, $listing, ['https://luigi.example.org/a.jpg'])
            ->assertStatus(202)
            ->assertJsonPath('photos.0.status', 'pending');

        $photo = BusinessPhoto::query()->firstOrFail();
        Queue::assertPushedOn(ReadBusinessWebsite::QUEUE, ImportBusinessPhoto::class, function (ImportBusinessPhoto $job) use ($photo) {
            return $job->photoId === $photo->id && ! str_contains(serialize($job), 'luigi');
        });
        $this->assertSame([], $this->web->requested, 'Nothing is fetched inside the request.');

        // A pending import no worker picked up is reported as failed, not left spinning.
        $this->travel(11)->minutes();
        $this->actingAs($owner)->getJson($this->base($listing))
            ->assertOk()
            ->assertJsonPath('photos.0.status', 'failed')
            ->assertJsonPath('photos.0.reason', 'timeout');
    }

    public function test_image_mode_takes_only_images_and_stops_at_the_size_cap(): void
    {
        config(['gocha.business_photos.max_download_bytes' => 64 * 1024]);
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $urls = [
            'https://luigi.example.org/page.jpg',
            'https://luigi.example.org/vector.svg',
            'https://luigi.example.org/huge.jpg',
            'https://luigi.example.org/fake.jpg',
        ];
        $this->websiteRead($listing, $urls);
        $this->web->host('luigi.example.org', '93.184.216.34')
            ->page($urls[0], str_repeat('<p>not a picture</p>', 1000))
            ->page($urls[1], '<svg xmlns="http://www.w3.org/2000/svg"/>', 200, ['Content-Type' => 'image/svg+xml'])
            ->page($urls[2], $this->jpeg(300, 300).str_repeat("\0", 1024 * 1024), 200, ['Content-Type' => 'image/jpeg'])
            ->page($urls[3], str_repeat('A', 4000), 200, ['Content-Type' => 'image/png']);

        $this->import($owner, $listing, $urls)->assertStatus(202);

        $rows = BusinessPhoto::query()->get()->keyBy('source_url');
        $this->assertSame('not_image', $rows[$urls[0]]->reason);
        $this->assertSame('not_image', $rows[$urls[1]]->reason);
        $this->assertSame(BusinessPhotoProcessor::TOO_LARGE, $rows[$urls[2]]->reason);
        // The header said PNG; the bytes are not an image.
        $this->assertSame(BusinessPhotoProcessor::UNSUPPORTED, $rows[$urls[3]]->reason);
        $this->assertSame([], Storage::disk('public')->allFiles());

        // Refused on headers: no body byte of the HTML page or the SVG was read,
        // and the oversized image stopped near the cap instead of streaming 1 MB.
        $this->assertLessThan(64 * 1024 + 8192 + 4000 + 1, $this->web->bytesServed);
    }
}
