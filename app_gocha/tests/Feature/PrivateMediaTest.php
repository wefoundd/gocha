<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VerificationSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Plan task 1A-16: chat media and verification documents are private. */
class PrivateMediaTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('private');
        $this->freezeTime();
    }

    public function test_payloads_carry_signed_urls_and_files_are_on_the_private_disk(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();

        $sent = $this->sendImage($alice, $conversationId);
        $url = $sent['mediaUrl'];

        $this->assertStringContainsString('/api/media/conversation-media/'.$alice->id.'/', $url);
        $this->assertStringContainsString('expires=', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringNotContainsString('/storage/', $url);
        $this->assertCount(1, Storage::disk('private')->allFiles("conversation-media/{$alice->id}"));
        $this->assertSame([], Storage::disk('public')->allFiles());

        // The other participant gets the same signed URL from the message list.
        $this->actingAs($bob)->getJson("/api/conversations/{$conversationId}/messages")
            ->assertOk()
            ->assertJsonPath('messages.0.mediaUrl', $url);
    }

    public function test_a_valid_signature_streams_the_file_with_safe_headers(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $sent = $this->sendImage($alice, $conversationId);
        $stored = Storage::disk('private')->allFiles("conversation-media/{$alice->id}")[0];

        $this->app['auth']->forgetGuards();
        $response = $this->get($sent['mediaUrl'])->assertOk();

        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertSame(Storage::disk('private')->get($stored), $this->body($response));
    }

    public function test_files_download_as_attachments_and_audio_supports_range_requests(): void
    {
        [$alice, , $conversationId] = $this->chat();

        $file = $this->actingAs($alice)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'file',
            'file' => UploadedFile::fake()->createWithContent('Quote 2026.pdf', self::PDF),
        ])->assertCreated()->json('message');

        $voice = $this->actingAs($alice)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'voice',
            'durationSec' => 3,
            'file' => UploadedFile::fake()->createWithContent('voice.m4a', $this->m4a()),
        ])->assertCreated()->json('message');

        $this->app['auth']->forgetGuards();

        $pdf = $this->get($file['mediaUrl'])->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="Quote 2026.pdf"', $pdf->headers->get('Content-Disposition'));

        $audio = $this->get($voice['mediaUrl'], ['Range' => 'bytes=0-3'])->assertStatus(206);
        $this->assertSame('audio/mp4', $audio->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $audio->headers->get('Content-Disposition'));
        $this->assertSame('bytes', $audio->headers->get('Accept-Ranges'));
        $this->assertSame(substr($this->m4a(), 0, 4), $this->body($audio));
    }

    public function test_expired_tampered_or_unsigned_urls_are_refused(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $url = $this->sendImage($alice, $conversationId)['mediaUrl'];
        $other = $this->sendImage($alice, $conversationId)['mediaUrl'];
        $this->app['auth']->forgetGuards();

        // Another file's path with this file's signature.
        $otherPath = (string) parse_url($other, PHP_URL_PATH);
        $tampered = preg_replace('~/api/media/[^?]+~', $otherPath, $url);
        $this->assertNotSame($url, $tampered);
        $this->get($tampered)->assertForbidden();

        // A changed signature, or none at all.
        $this->get(preg_replace('/signature=([0-9a-f])/', 'signature=0$1', $url))->assertForbidden();
        $this->get(strtok($url, '?'))->assertForbidden();

        // Asking for a download under a different name changes the signed query.
        $this->get($url.'&dl=1')->assertForbidden();

        $this->get($url)->assertOk();
        $this->travel(8)->hours();
        $this->get($url)->assertForbidden();
    }

    public function test_offer_images_are_private_and_signed(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Giveaways',
            'participantUserIds' => [$bob->id],
        ])->json('conversation.id');

        $imageUrl = $this->actingAs($alice)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'offer',
            'title' => 'Free chair',
            'image' => UploadedFile::fake()->image('chair.jpg', 40, 40),
        ])->assertCreated()->json('message.post.offer.imageUrl');

        $this->assertStringContainsString('/api/media/conversation-posts/'.$alice->id.'/', $imageUrl);
        $this->assertCount(1, Storage::disk('private')->allFiles("conversation-posts/{$alice->id}"));
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->app['auth']->forgetGuards();
        $this->get($imageUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_files_not_yet_migrated_are_served_from_the_old_public_disk(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $sent = $this->sendImage($alice, $conversationId);
        $private = Storage::disk('private');
        $path = $private->allFiles("conversation-media/{$alice->id}")[0];

        // As if uploaded before 1A-16: only a public copy exists.
        Storage::disk('public')->put($path, $private->get($path));
        $private->delete($path);

        $this->app['auth']->forgetGuards();
        $this->assertSame(Storage::disk('public')->get($path), $this->body($this->get($sent['mediaUrl'])->assertOk()));

        Storage::disk('public')->delete($path);
        $this->get($sent['mediaUrl'])->assertNotFound();
    }

    public function test_verification_documents_are_private_and_admin_only(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);

        $submitted = $this->actingAs($owner)->post('/api/verifications/user', [
            'document' => UploadedFile::fake()->image('passport.jpg', 40, 40),
        ])->assertCreated()->assertJsonPath('submission.documentUrl', null);

        $submission = VerificationSubmission::query()->findOrFail($submitted->json('submission.id'));
        Storage::disk('private')->assertExists($submission->document_path);
        $this->assertSame([], Storage::disk('public')->allFiles());

        // The owner's own list never carries a link to the document.
        $this->actingAs($owner)->getJson('/api/verifications/mine')
            ->assertOk()
            ->assertJsonPath('submissions.0.documentUrl', null);

        // Non-admins cannot reach the admin list that hands out document links.
        $this->actingAs($owner)->getJson('/api/admin/verifications')->assertForbidden();

        $documentUrl = $this->actingAs($admin)->getJson('/api/admin/verifications')
            ->assertOk()
            ->json('submissions.0.documentUrl');
        $this->assertStringContainsString("/api/media/verification/{$submission->id}?", $documentUrl);

        // Without the admin-issued signature the document is refused.
        $this->app['auth']->forgetGuards();
        $this->get("/api/media/verification/{$submission->id}")->assertForbidden();
        $this->actingAs($owner)->get("/api/media/verification/{$submission->id}")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->get($documentUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_migration_command_copies_verifies_and_deletes_in_separate_steps(): void
    {
        $public = Storage::disk('public');
        $private = Storage::disk('private');
        $moved = [
            'conversation-media/7/a.jpg' => 'image-a',
            'conversation-posts/7/b.png' => 'image-b',
            'verification/user/c.jpg' => 'passport',
        ];
        foreach ($moved as $path => $content) {
            $public->put($path, $content);
        }
        $public->put('avatars/7.png', 'avatar');

        // Dry run: reports, writes nothing.
        $this->artisan('gocha:media-make-private', ['--dry-run' => true])
            ->expectsOutputToContain('dry_run would_copy=3')
            ->assertSuccessful();
        $this->assertSame([], $private->allFiles());

        // Copy: private copies appear, public copies stay for shipped clients.
        $this->artisan('gocha:media-make-private')
            ->expectsOutputToContain('copied=3')
            ->expectsOutputToContain('failed=0')
            ->assertSuccessful();
        foreach ($moved as $path => $content) {
            $this->assertSame($content, $private->get($path));
            $public->assertExists($path);
        }
        $private->assertMissing('avatars/7.png');
        $this->assertSame([], array_filter($private->allFiles(), fn ($f) => str_ends_with($f, '.copying')));

        // Rerun: nothing left to do.
        $this->artisan('gocha:media-make-private')
            ->expectsOutputToContain('copied=0')
            ->expectsOutputToContain('already_private=3')
            ->assertSuccessful();

        // A private copy that does not match is never trusted by the delete step.
        $private->put('verification/user/c.jpg', 'corrupt');
        $this->artisan('gocha:media-make-private', ['--delete-public' => true, '--dry-run' => true])
            ->expectsOutputToContain('kept_not_copied verification/user/c.jpg')
            ->assertFailed();
        $public->assertExists('conversation-media/7/a.jpg');

        // The copy step repairs it (resumable), then the delete step removes the public copies.
        $this->artisan('gocha:media-make-private')->expectsOutputToContain('copied=1')->assertSuccessful();
        $this->artisan('gocha:media-make-private', ['--delete-public' => true])
            ->expectsOutputToContain('deleted=3')
            ->expectsOutputToContain('kept_not_copied=0')
            ->assertSuccessful();
        foreach ($moved as $path => $content) {
            $public->assertMissing($path);
            $this->assertSame($content, $private->get($path));
        }
        $public->assertExists('avatars/7.png');

        // Rerun of the delete step is a no-op.
        $this->artisan('gocha:media-make-private', ['--delete-public' => true])
            ->expectsOutputToContain('scanned=0')
            ->assertSuccessful();
    }

    public function test_account_deletion_removes_private_and_legacy_files(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendImage($alice, $conversationId);
        $this->actingAs($alice)->post('/api/verifications/user', [
            'document' => UploadedFile::fake()->image('passport.jpg', 40, 40),
        ])->assertCreated();
        $this->sendImage($bob, $conversationId);

        $private = Storage::disk('private');
        $public = Storage::disk('public');
        $this->assertNotSame([], $private->allFiles("conversation-media/{$alice->id}"));
        $this->assertNotSame([], $private->allFiles('verification'));

        // Pre-1A-16 copies still on the public disk go too.
        $public->put("conversation-media/{$alice->id}/old.jpg", 'old');
        $public->put("conversation-posts/{$alice->id}/old-offer.jpg", 'old');

        $this->actingAs($alice)->postJson('/api/account/delete', ['confirm' => 'DELETE'])->assertOk();

        $this->assertSame([], $private->allFiles("conversation-media/{$alice->id}"));
        $this->assertSame([], $private->allFiles('verification'));
        $this->assertSame([], $public->allFiles("conversation-media/{$alice->id}"));
        $this->assertSame([], $public->allFiles("conversation-posts/{$alice->id}"));
        // Bob's media is untouched.
        $this->assertCount(1, $private->allFiles("conversation-media/{$bob->id}"));
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function chat(): array
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');

        return [$alice, $bob, $conversationId];
    }

    /** @return array<string, mixed> */
    private function sendImage(User $sender, int $conversationId): array
    {
        return $this->actingAs($sender)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'image',
            'image' => UploadedFile::fake()->image('photo.png', 20, 20),
        ])->assertCreated()->json('message');
    }

    private function body(TestResponse $response): string
    {
        ob_start();
        $response->baseResponse->sendContent();

        return (string) ob_get_clean();
    }

    /** A minimal MPEG-4 audio header: enough for the upload inspector to see an m4a. */
    private function m4a(): string
    {
        return "\x00\x00\x00\x1CftypM4A \x00\x00\x00\x00M4A mp42isom".str_repeat("\x00", 400);
    }
}
