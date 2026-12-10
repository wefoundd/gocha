<?php

namespace Tests\Feature;

use App\Events\Chat\MessageCreated;
use App\Models\ConversationParticipant;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Chat\VoiceTranscoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

/**
 * Voice notes and files in chat (plan task 1A-14): what is accepted, who may
 * send and read, and the payload both new and shipped app builds receive.
 */
class ChatVoiceFileMessageTest extends TestCase
{
    use RefreshDatabase;

    /** Every field the shipped 1.0.1 app reads from a message (messageMapping.ts on main). */
    private const SHIPPED_MESSAGE_KEYS = [
        'id', 'type', 'text', 'originalText', 'isTranslated', 'sourceLanguage', 'sentAt',
        'senderUserId', 'senderName', 'senderAvatarLabel', 'isOutgoing', 'status', 'post',
        'mediaUrl', 'fileName', 'mimeType',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('private');
        // Signed media URLs carry an expiry; a fixed clock keeps them comparable.
        $this->freezeTime();
    }

    public function test_a_voice_note_is_stored_and_returned_with_its_duration(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();

        $sent = $this->actingAs($alice)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'voice',
            'durationSec' => 12,
            'file' => $this->m4a('voice-1700000000.m4a'),
        ])->assertCreated()
            ->assertJsonPath('message.type', 'voice')
            ->assertJsonPath('message.text', '')
            ->assertJsonPath('message.mimeType', 'audio/mp4')
            ->assertJsonPath('message.durationSec', 12)
            ->assertJsonPath('message.isOutgoing', true)
            ->json('message');

        $this->assertSame(strlen($this->m4aBytes()), $sent['fileSize']);
        $this->assertStringEndsWith('.m4a', (string) parse_url($sent['mediaUrl'], PHP_URL_PATH));
        $this->assertCount(1, Storage::disk('private')->allFiles("conversation-media/{$alice->id}"));

        $this->actingAs($bob)->getJson("/api/conversations/{$conversationId}/messages")
            ->assertOk()
            ->assertJsonPath('messages.0.type', 'voice')
            ->assertJsonPath('messages.0.mediaUrl', $sent['mediaUrl'])
            ->assertJsonPath('messages.0.durationSec', 12)
            ->assertJsonPath('messages.0.isOutgoing', false);

        // The chat list shows words, not an empty line.
        $this->actingAs($bob)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.preview', 'Voice message')
            ->assertJsonPath('conversations.0.unreadCount', 1);
        $this->actingAs($alice)->getJson('/api/conversations')
            ->assertJsonPath('conversations.0.preview', 'You: Voice message');
    }

    public function test_a_voice_note_needs_a_duration(): void
    {
        [$alice, , $conversationId] = $this->directChat();

        $this->actingAs($alice)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'voice',
            'file' => $this->m4a(),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');
    }

    public function test_a_file_is_stored_with_its_name_size_and_caption(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $pdf = "%PDF-1.4\n".str_repeat('x', 500);

        $sent = $this->actingAs($alice)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'file',
            'text' => 'The quote',
            'file' => UploadedFile::fake()->createWithContent('../Quote 2026.PDF', $pdf),
        ])->assertCreated()
            ->assertJsonPath('message.type', 'file')
            ->assertJsonPath('message.text', 'The quote')
            ->assertJsonPath('message.fileName', 'Quote 2026.PDF')
            ->assertJsonPath('message.mimeType', 'application/pdf')
            ->assertJsonPath('message.fileSize', strlen($pdf))
            ->json('message');

        $this->assertArrayNotHasKey('durationSec', $sent);
        // The stored name and extension are the server's, never the client's.
        $this->assertMatchesRegularExpression('~/api/media/conversation-media/'.$alice->id.'/[A-Za-z0-9]{40}\.pdf$~', (string) parse_url($sent['mediaUrl'], PHP_URL_PATH));

        $this->actingAs($bob)->getJson("/api/conversations/{$conversationId}/messages")
            ->assertJsonPath('messages.0.fileName', 'Quote 2026.PDF')
            ->assertJsonPath('messages.0.mediaUrl', $sent['mediaUrl']);
    }

    public function test_a_file_without_a_caption_previews_as_its_name(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();

        $this->actingAs($alice)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'file',
            'file' => UploadedFile::fake()->createWithContent('notes.txt', "Buy milk\nCall Sam\n"),
        ])->assertCreated()->assertJsonPath('message.mimeType', 'text/plain');

        $this->actingAs($bob)->getJson('/api/conversations')
            ->assertJsonPath('conversations.0.preview', 'notes.txt');
    }

    public function test_the_real_content_decides_the_type_not_the_client(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        $executable = "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF".str_repeat("\x00", 200);

        // A program renamed to .pdf and announced as a PDF.
        $this->sendFile($alice, $conversationId, 'file', new UploadedFile(
            $this->tempFile($executable), 'invoice.pdf', 'application/pdf', null, true,
        ))->assertStatus(422)->assertJsonPath('code', 'UNSUPPORTED_FILE_TYPE');

        // A program renamed to .txt: binary content is not text.
        $this->sendFile($alice, $conversationId, 'file', UploadedFile::fake()->createWithContent('readme.txt', $executable))
            ->assertStatus(422)->assertJsonPath('code', 'UNSUPPORTED_FILE_TYPE');

        // Types that a browser would run are never accepted, whatever they contain.
        foreach (['page.html', 'drawing.svg', 'shell.php', 'setup.exe', 'noextension'] as $name) {
            $this->sendFile($alice, $conversationId, 'file', UploadedFile::fake()->createWithContent($name, '<script>alert(1)</script>'))
                ->assertStatus(422)->assertJsonPath('code', 'UNSUPPORTED_FILE_TYPE');
        }

        // Text announced as audio is not a voice note.
        $this->sendFile($alice, $conversationId, 'voice', new UploadedFile(
            $this->tempFile(str_repeat('not audio ', 50)), 'voice.m4a', 'audio/mp4', null, true,
        ), ['durationSec' => 3])->assertStatus(422)->assertJsonPath('code', 'UNSUPPORTED_FILE_TYPE');

        // A PDF is not a voice note either.
        $this->sendFile($alice, $conversationId, 'voice', new UploadedFile(
            $this->tempFile("%PDF-1.4\n".str_repeat('x', 100)), 'voice.m4a', 'audio/mp4', null, true,
        ), ['durationSec' => 3])->assertStatus(422)->assertJsonPath('code', 'UNSUPPORTED_FILE_TYPE');

        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_a_wrong_client_mime_type_does_not_block_a_real_recording(): void
    {
        [$alice, , $conversationId] = $this->directChat();

        // Phones and browsers label the same AAC recording in different ways.
        foreach (['audio/x-m4a', 'video/mp4', 'application/octet-stream'] as $clientMime) {
            $this->sendFile($alice, $conversationId, 'voice', new UploadedFile(
                $this->tempFile($this->m4aBytes()), 'voice.m4a', $clientMime, null, true,
            ), ['durationSec' => 4])
                ->assertCreated()
                ->assertJsonPath('message.mimeType', 'audio/mp4');
        }
    }

    public function test_uploads_over_the_size_limit_are_refused(): void
    {
        [$alice, , $conversationId] = $this->directChat();

        $this->sendFile($alice, $conversationId, 'file', UploadedFile::fake()->create('big.pdf', 20481))
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('errors.file.0', 'This file is too large. The limit is 20 MB.');

        $this->sendFile($alice, $conversationId, 'voice', UploadedFile::fake()->create('long.m4a', 10241), ['durationSec' => 60])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_only_participants_can_send_or_read(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        $stranger = User::factory()->create();

        $this->actingAs($alice)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'voice',
            'durationSec' => 5,
            'file' => $this->m4a(),
        ])->assertCreated();

        $this->sendFile($stranger, $conversationId, 'voice', $this->m4a(), ['durationSec' => 5])->assertForbidden();
        $this->sendFile($stranger, $conversationId, 'file', UploadedFile::fake()->createWithContent('a.txt', 'hello'))
            ->assertForbidden();
        $this->actingAs($stranger)->getJson("/api/conversations/{$conversationId}/messages")->assertForbidden();

        $this->assertDatabaseCount('messages', 1);
    }

    public function test_blocked_people_cannot_send_and_are_left_out_of_a_group(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $carol = User::factory()->create();
        $groupId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Neighbours',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');

        UserBlock::query()->create(['blocker_user_id' => $bob->id, 'blocked_user_id' => $alice->id]);

        $this->sendFile($alice, $conversationId, 'voice', $this->m4a(), ['durationSec' => 5])
            ->assertForbidden()->assertJsonPath('code', 'USER_BLOCKED');
        $this->sendFile($bob, $conversationId, 'file', UploadedFile::fake()->createWithContent('a.txt', 'hello'))
            ->assertForbidden()->assertJsonPath('code', 'USER_BLOCKED');
        $this->assertSame([], Storage::disk('private')->allFiles());

        // In a group the message is sent, but the person who blocked the sender never gets it.
        Event::fake([MessageCreated::class]);
        $this->sendFile($alice, $groupId, 'voice', $this->m4a(), ['durationSec' => 5])->assertCreated();

        $notified = Event::dispatched(MessageCreated::class)
            ->flatMap(fn (array $args) => $args[0]->userIds)
            ->sort()->values()->all();
        $this->assertSame([$alice->id, $carol->id], $notified);

        $this->actingAs($bob)->getJson("/api/conversations/{$groupId}/messages")
            ->assertOk()->assertJsonCount(0, 'messages');
        $this->actingAs($carol)->getJson("/api/conversations/{$groupId}/messages")
            ->assertOk()->assertJsonCount(1, 'messages');

        $unread = fn (User $user) => (int) ConversationParticipant::query()
            ->where('conversation_id', $groupId)->where('user_id', $user->id)->value('unread_count');
        $this->assertSame(0, $unread($bob));
        $this->assertSame(1, $unread($carol));
    }

    public function test_the_realtime_event_carries_the_same_message_as_the_api(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        Event::fake([MessageCreated::class]);

        $sent = $this->sendFile($alice, $conversationId, 'voice', $this->m4a(), ['durationSec' => 9])
            ->assertCreated()->json('message');

        $events = Event::dispatched(MessageCreated::class)->map(fn (array $args) => $args[0]);
        $toSender = $events->first(fn (MessageCreated $event) => in_array($alice->id, $event->userIds, true));
        $toBob = $events->first(fn (MessageCreated $event) => in_array($bob->id, $event->userIds, true));

        $this->assertSame($sent, $toSender->payload['message']);
        $this->assertSame('voice', $toBob->payload['message']['type']);
        $this->assertSame($sent['mediaUrl'], $toBob->payload['message']['mediaUrl']);
        $this->assertSame(9, $toBob->payload['message']['durationSec']);
        $this->assertFalse($toBob->payload['message']['isOutgoing']);
    }

    /**
     * Shipped 1.0.1 builds already map `voice` and `file` and draw them from
     * these fields, so the new types must keep every one of them, with text as
     * a string, in the unpaginated list those builds call.
     */
    public function test_shipped_builds_get_every_field_they_read(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();

        $this->sendFile($alice, $conversationId, 'voice', $this->m4a(), ['durationSec' => 7])->assertCreated();
        $this->sendFile($alice, $conversationId, 'file', UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.7\n".str_repeat('x', 50)))
            ->assertCreated();
        $image = $this->actingAs($alice)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'image',
            'image' => UploadedFile::fake()->image('photo.png', 20, 20),
        ])->assertCreated()->json('message');

        // Images are unchanged: no new fields appear on a type old builds already use.
        $this->assertArrayNotHasKey('fileSize', $image);
        $this->assertArrayNotHasKey('durationSec', $image);

        $messages = $this->actingAs($bob)->getJson("/api/conversations/{$conversationId}/messages")
            ->assertOk()->assertJsonMissingPath('paging')->json('messages');

        $this->assertSame(['voice', 'file', 'image'], array_column($messages, 'type'));
        foreach ($messages as $message) {
            foreach (self::SHIPPED_MESSAGE_KEYS as $key) {
                $this->assertArrayHasKey($key, $message, "{$message['type']} is missing {$key}");
            }
            $this->assertIsString($message['id']);
            $this->assertIsString($message['text']);
            $this->assertIsString($message['mediaUrl']);
            $this->assertIsString($message['fileName']);
            $this->assertEmpty($message['post']);
        }

        // The chat list preview is plain text an old build can show as is.
        $this->actingAs($bob)->getJson('/api/conversations')
            ->assertJsonPath('conversations.0.preview', 'Photo');
    }

    public function test_a_browser_recording_is_kept_as_it_is_when_ffmpeg_is_missing(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        config(['gocha.voice.ffmpeg_path' => '/nonexistent/ffmpeg']);

        $sent = $this->sendFile($alice, $conversationId, 'voice', new UploadedFile(
            $this->tempFile($this->webmHeader().str_repeat("\x00", 300)), 'voice.webm', 'audio/webm;codecs=opus', null, true,
        ), ['durationSec' => 6])->assertCreated()
            ->assertJsonPath('message.mimeType', 'audio/webm')
            ->assertJsonPath('message.durationSec', 6)
            ->json('message');

        $this->assertStringEndsWith('.webm', (string) parse_url($sent['mediaUrl'], PHP_URL_PATH));
    }

    /**
     * ffmpeg must not guess the input format or open anything but local files:
     * that guess is what crafted uploads use to read server files or call URLs.
     */
    public function test_ffmpeg_is_told_the_format_and_limited_to_local_files(): void
    {
        config(['gocha.voice.ffmpeg_path' => '/usr/bin/ffmpeg']);
        $transcoder = new VoiceTranscoder;

        foreach (['webm', 'ogg'] as $format) {
            $command = $transcoder->command('/tmp/in.upload', '/tmp/out.m4a', $format);
            $input = array_search('-i', $command, true);

            $this->assertSame('/usr/bin/ffmpeg', $command[0]);
            $this->assertSame('/tmp/in.upload', $command[$input + 1]);
            // Both options only apply to the input when they come before -i.
            $this->assertSame(['-protocol_whitelist', 'file', '-f', $format], array_slice($command, $input - 4, 4));
            $this->assertContains('-nostdin', $command);
            // One input, and the only path written is the target, last.
            $this->assertCount(1, array_keys($command, '-i', true));
            $this->assertSame('/tmp/out.m4a', end($command));
            $this->assertSame(
                ['/tmp/in.upload', '/tmp/out.m4a'],
                array_values(array_filter($command, fn (string $arg) => str_starts_with($arg, '/tmp/'))),
            );
        }

        // A format the inspector did not detect is never handed to ffmpeg.
        $this->assertNull($transcoder->toM4a('/tmp/in.upload', 'hls'));
        $this->assertNull($transcoder->toM4a('/tmp/in.upload', 'concat'));
    }

    public function test_a_browser_recording_becomes_m4a_when_ffmpeg_is_installed(): void
    {
        $webm = $this->recordWebmWithFfmpeg();
        if ($webm === null) {
            $this->markTestSkipped('ffmpeg with libopus is not installed here.');
        }
        [$alice, , $conversationId] = $this->directChat();

        $sent = $this->sendFile($alice, $conversationId, 'voice', new UploadedFile(
            $webm, 'voice.webm', 'audio/webm', null, true,
        ), ['durationSec' => 1])->assertCreated()
            ->assertJsonPath('message.mimeType', 'audio/mp4')
            ->assertJsonPath('message.fileName', 'voice-message.m4a')
            ->json('message');

        $files = Storage::disk('private')->allFiles("conversation-media/{$alice->id}");
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.m4a', $files[0]);
        $stored = Storage::disk('private')->get($files[0]);
        $this->assertSame('ftyp', substr($stored, 4, 4));
        $this->assertSame(strlen($stored), $sent['fileSize']);
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function directChat(): array
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversationId = $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');

        return [$alice, $bob, (int) $conversationId];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function sendFile(User $user, int $conversationId, string $type, UploadedFile $file, array $extra = [])
    {
        return $this->actingAs($user)->post(
            "/api/conversations/{$conversationId}/messages",
            ['type' => $type, 'file' => $file, ...$extra],
            ['Accept' => 'application/json'],
        );
    }

    private function m4a(string $name = 'voice.m4a'): UploadedFile
    {
        return new UploadedFile($this->tempFile($this->m4aBytes()), $name, 'audio/mp4', null, true);
    }

    /** The start of an AAC recording as phones write it: an MPEG-4 `ftyp` box. */
    private function m4aBytes(): string
    {
        return "\x00\x00\x00\x1CftypM4A \x00\x00\x00\x00M4A mp42isom".str_repeat("\x00", 400);
    }

    /** The start of a WebM file: the EBML header naming the `webm` doctype. */
    private function webmHeader(): string
    {
        return "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x04";
    }

    private function tempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'gocha-test-');
        file_put_contents($path, $content);

        return $path;
    }

    /** One second of silence as WebM/Opus, or null when ffmpeg cannot make it. */
    private function recordWebmWithFfmpeg(): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'gocha-test-').'.webm';
        try {
            $process = new Process([
                (string) config('gocha.voice.ffmpeg_path'), '-nostdin', '-loglevel', 'error', '-y',
                '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=mono', '-t', '1', '-c:a', 'libopus', $path,
            ]);
            $process->setTimeout(20);
            $process->run();

            return $process->isSuccessful() && is_file($path) && filesize($path) > 0 ? $path : null;
        } catch (Throwable) {
            return null;
        }
    }
}
