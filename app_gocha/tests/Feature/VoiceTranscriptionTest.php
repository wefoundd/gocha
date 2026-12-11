<?php

namespace Tests\Feature;

use App\Events\Chat\MessageUpdated;
use App\Jobs\Chat\TranscribeVoiceMessage;
use App\Models\MessageTranscript;
use App\Models\User;
use App\Services\Chat\VoiceTranscriptionService;
use App\Services\Push\PushSender;
use App\Services\Push\PushTokenRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakePushSender;
use Tests\TestCase;

/**
 * Voice-note transcription (plan task 2-08, docs/design/transcription.md):
 * consent gates for sender and viewer, the job, budgets and the kill switch,
 * what each viewer sees, and that transcripts never leak or outlive the note.
 */
class VoiceTranscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const SPOKEN = 'Meet me at the north gate at six';

    private const TRANSLATED = 'Nos vemos en la puerta norte a las seis';

    /** @var list<string> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('private');
        config(['gocha.transcription.enabled' => true]);
        // No ffprobe: the duration is estimated from the file size (4000 bytes a second).
        config(['gocha.voice.ffprobe_path' => '/nonexistent/ffprobe']);

        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logs[] = $event->message.' '.json_encode($event->context);
        });
    }

    public function test_a_voice_note_is_transcribed_announced_and_translated_for_the_viewer(): void
    {
        $this->fakeOpenAi();
        Event::fake([MessageUpdated::class]);
        [$alice, $bob, $chat] = $this->directChat(bobLanguage: 'es');

        $sent = $this->sendVoice($alice, $chat)->assertCreated();

        // Sender: the original, in its detected language.
        $sent->assertJsonPath('message.transcript.status', 'done')
            ->assertJsonPath('message.transcript.text', self::SPOKEN)
            ->assertJsonPath('message.transcript.isTranslated', false)
            ->assertJsonPath('message.transcript.language', 'en');

        // Viewer reading Spanish: the translation, with the original kept.
        $this->actingAs($bob)->getJson("/api/conversations/{$chat}/messages")
            ->assertJsonPath('messages.0.transcript.status', 'done')
            ->assertJsonPath('messages.0.transcript.text', self::TRANSLATED)
            ->assertJsonPath('messages.0.transcript.originalText', self::SPOKEN)
            ->assertJsonPath('messages.0.transcript.isTranslated', true);

        // The audio went to OpenAI as a file from private storage, with the configured model.
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/audio/transcriptions')
            && $request->isMultipart()
            && collect($request->data())->contains(fn ($part) => $part['name'] === 'model' && $part['contents'] === 'gpt-transcribe'));

        Event::assertDispatched(MessageUpdated::class, fn (MessageUpdated $event) => $event->payload['reason'] === 'transcript');
    }

    public function test_nothing_is_transcribed_when_the_sender_has_not_consented(): void
    {
        $this->fakeOpenAi();
        [$alice, $bob, $chat] = $this->directChat();
        $alice->forceFill(['ai_features_enabled' => false])->save();

        $this->sendVoice($alice, $chat)->assertCreated()->assertJsonPath('message.transcript', null);

        Http::assertNothingSent();
        $this->assertSame(0, MessageTranscript::query()->count());
    }

    public function test_a_viewer_who_has_not_consented_never_sees_the_text(): void
    {
        $this->fakeOpenAi();
        [$alice, $bob, $chat] = $this->directChat();
        $bob->forceFill(['ai_features_enabled' => false])->save();

        $this->sendVoice($alice, $chat)->assertJsonPath('message.transcript.status', 'done');

        $this->actingAs($bob)->getJson("/api/conversations/{$chat}/messages")
            ->assertJsonPath('messages.0.transcript.status', 'unavailable')
            ->assertJsonPath('messages.0.transcript.text', null)
            ->assertJsonPath('messages.0.transcript.originalText', null);

        // The sender withdrawing consent later hides it from everyone, the sender too.
        $alice->forceFill(['ai_features_enabled' => false])->save();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/messages")
            ->assertJsonPath('messages.0.transcript.status', 'unavailable')
            ->assertJsonPath('messages.0.transcript.text', null);
    }

    public function test_the_kill_switch_off_means_no_transcript_and_no_call(): void
    {
        config(['gocha.transcription.enabled' => false]);
        $this->fakeOpenAi();
        [$alice, , $chat] = $this->directChat();

        $this->sendVoice($alice, $chat)->assertCreated()->assertJsonPath('message.transcript', null);

        Http::assertNothingSent();
        $this->assertSame(0, MessageTranscript::query()->count());
    }

    public function test_an_exhausted_budget_or_daily_cap_ends_softly_with_no_transcript(): void
    {
        $this->fakeOpenAi();
        [$alice, , $chat] = $this->directChat();

        config(['gocha.transcription.hourly_budget' => 0]);
        $this->sendVoice($alice, $chat)->assertCreated()
            ->assertJsonPath('message.transcript.status', 'unavailable')
            ->assertJsonPath('message.transcript.text', null);
        $this->assertSame('budget', MessageTranscript::query()->latest('id')->value('reason'));

        config(['gocha.transcription.hourly_budget' => 100, 'gocha.transcription.daily_seconds_per_user' => 30]);
        $this->sendVoice($alice, $chat, 31)->assertCreated()
            ->assertJsonPath('message.transcript.status', 'unavailable');
        $this->assertSame('daily_cap', MessageTranscript::query()->latest('id')->value('reason'));

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/audio/transcriptions'));
    }

    public function test_an_openai_error_fails_softly_and_logs_ids_only(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'boom']], 500)]);
        [$alice, , $chat] = $this->directChat();

        $this->sendVoice($alice, $chat)->assertCreated()
            ->assertJsonPath('message.transcript.status', 'failed')
            ->assertJsonPath('message.transcript.text', null);

        $this->assertNotEmpty(array_filter($this->logs, fn (string $line) => str_contains($line, 'gocha.transcription.failed')));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_transcript_never_reaches_push_logs_or_the_queue(): void
    {
        config(['gocha.push.enabled' => true, 'gocha.push.collapse_seconds' => 0]);
        $push = new FakePushSender;
        $this->app->instance(PushSender::class, $push);
        $this->fakeOpenAi();
        [$alice, $bob, $chat] = $this->directChat(bobLanguage: 'es');
        app(PushTokenRegistry::class)->register($bob, 'device-bob-00001', 'android', 'fcm-token-bob', '1.0.2');

        $messageId = (int) $this->sendVoice($alice, $chat)->json('message.id');
        $this->assertSame(MessageTranscript::DONE, MessageTranscript::query()->value('status'));

        $toBob = $push->sentTo($bob->id);
        $this->assertNotEmpty($toBob);
        foreach ($push->sent as $message) {
            $this->assertStringNotContainsString('north gate', json_encode((array) $message));
            $this->assertStringNotContainsString('puerta norte', json_encode((array) $message));
        }
        $this->assertStringContainsString('Voice message', $toBob[0]->body);

        foreach ($this->logs as $line) {
            $this->assertStringNotContainsString('north gate', $line);
            $this->assertStringNotContainsString('puerta norte', $line);
        }

        // The job holds an id only, so a failed_jobs row could not hold the text either.
        $serialized = serialize(new TranscribeVoiceMessage($messageId));
        $this->assertStringNotContainsString('north gate', $serialized);
        $this->assertSame(0, DB::table('failed_jobs')->count());

        // Stored encrypted, so the raw column does not hold it either.
        $this->assertStringNotContainsString('north gate', (string) DB::table('message_transcripts')->value('text'));
    }

    public function test_the_transcript_is_deleted_with_the_message_and_with_the_account(): void
    {
        $this->fakeOpenAi();
        [$alice, $bob, $chat] = $this->directChat();

        $first = (int) $this->sendVoice($alice, $chat)->json('message.id');
        $this->sendVoice($alice, $chat)->assertCreated();
        $this->assertSame(2, MessageTranscript::query()->count());

        // Delete for me keeps it for the others.
        $this->actingAs($bob)->postJson("/api/conversations/{$chat}/messages/{$first}/delete", ['scope' => 'me'])->assertOk();
        $this->assertSame(2, MessageTranscript::query()->count());

        $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages/{$first}/delete", ['scope' => 'everyone'])->assertOk();
        $this->assertFalse(MessageTranscript::query()->where('message_id', $first)->exists());
        $this->assertSame(1, MessageTranscript::query()->count());

        $this->actingAs($alice)->postJson('/api/account/delete', ['confirm' => 'DELETE'])->assertOk();
        $this->assertSame(0, MessageTranscript::query()->count());
    }

    public function test_a_sync_queue_outside_local_never_calls_openai_in_the_request(): void
    {
        $this->fakeOpenAi();
        [$alice, , $chat] = $this->directChat();
        config(['queue.default' => 'sync']);
        $this->app['env'] = 'production';

        try {
            $this->sendVoice($alice, $chat)->assertCreated()->assertJsonPath('message.transcript', null);
        } finally {
            $this->app['env'] = 'testing';
        }

        Http::assertNothingSent();
        $this->assertSame(0, MessageTranscript::query()->count());
    }

    public function test_a_fake_short_duration_cannot_get_past_the_daily_cap(): void
    {
        $this->fakeOpenAi();
        [$alice, , $chat] = $this->directChat();
        config(['gocha.transcription.daily_seconds_per_user' => 30]);

        // Claims 1 second; 200 KB is about 50 seconds at the estimate rate.
        $this->sendVoice($alice, $chat, 1, 200_000)->assertCreated()
            ->assertJsonPath('message.transcript.status', 'unavailable');
        $this->assertSame('daily_cap', MessageTranscript::query()->value('reason'));

        // The refused note gave its share back: a short one still fits.
        $this->sendVoice($alice, $chat, 1)->assertJsonPath('message.transcript.status', 'done');

        // And the number of notes is capped too.
        config(['gocha.transcription.daily_notes_per_user' => 1]);
        $this->sendVoice($alice, $chat, 1)->assertJsonPath('message.transcript.status', 'unavailable');
        Http::assertSentCount(1);
    }

    public function test_a_claimed_row_is_never_transcribed_twice(): void
    {
        config(['gocha.transcription.enabled' => false]);
        [$alice, , $chat] = $this->directChat();
        $id = (int) $this->sendVoice($alice, $chat)->json('message.id');
        config(['gocha.transcription.enabled' => true]);
        MessageTranscript::query()->create(['message_id' => $id, 'status' => MessageTranscript::PROCESSING]);
        $this->fakeOpenAi();

        $this->assertNull(app(VoiceTranscriptionService::class)->transcribe($id));
        Http::assertNothingSent();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/messages")
            ->assertJsonPath('messages.0.transcript.status', 'pending');
    }

    public function test_transcript_translation_has_its_own_budget_and_never_opens_the_circuit(): void
    {
        $this->fakeOpenAi();
        config(['gocha.transcription.translation_hourly_budget' => 0]);
        [$alice, $bob, $chat] = $this->directChat(bobLanguage: 'es');

        $this->sendVoice($alice, $chat)->assertJsonPath('message.transcript.status', 'done');

        $this->actingAs($bob)->getJson("/api/conversations/{$chat}/messages")
            ->assertJsonPath('messages.0.transcript.text', self::SPOKEN)
            ->assertJsonPath('messages.0.transcript.isTranslated', false);
        $this->assertNull(Cache::get('openai:circuit'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/chat/completions'));
    }

    public function test_an_unknown_language_is_not_fanned_out_to_translation(): void
    {
        Http::fake([
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => self::SPOKEN, 'languages' => []]),
            'api.openai.com/v1/chat/completions' => Http::response([], 500),
        ]);
        [$alice, , $chat] = $this->directChat(bobLanguage: 'es');

        $this->sendVoice($alice, $chat)->assertJsonPath('message.transcript.status', 'done')
            ->assertJsonPath('message.transcript.language', null);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/chat/completions'));
    }

    public function test_turning_ai_off_wipes_the_senders_transcripts_and_tells_the_chat(): void
    {
        $this->fakeOpenAi();
        [$alice, $bob, $chat] = $this->directChat(bobLanguage: 'es');
        $this->sendVoice($alice, $chat)->assertJsonPath('message.transcript.status', 'done');
        Event::fake([MessageUpdated::class]);

        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();

        $row = MessageTranscript::query()->first();
        $this->assertSame(MessageTranscript::UNAVAILABLE, $row->status);
        $this->assertNull($row->text);
        $this->assertNull($row->translations);
        Event::assertDispatched(MessageUpdated::class, fn (MessageUpdated $event) => $event->payload['reason'] === 'transcript'
            && $event->payload['message']['transcript']['text'] === null);
    }

    private function fakeOpenAi(): void
    {
        Http::fake([
            'api.openai.com/v1/audio/transcriptions' => Http::response([
                'text' => self::SPOKEN,
                'languages' => [['code' => 'en']],
            ]),
            'api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode(['source' => 'en', 'text' => self::TRANSLATED])]]],
            ]),
        ]);
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function directChat(string $bobLanguage = 'en'): array
    {
        $alice = User::factory()->aiEnabled()->create(['name' => 'Alice', 'language' => 'en']);
        $bob = User::factory()->aiEnabled()->create(['language' => $bobLanguage]);
        $conversationId = $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');

        return [$alice, $bob, (int) $conversationId];
    }

    private function sendVoice(User $user, int $conversationId, int $seconds = 12, int $padBytes = 400)
    {
        $path = tempnam(sys_get_temp_dir(), 'gocha-test-');
        file_put_contents($path, "\x00\x00\x00\x1CftypM4A \x00\x00\x00\x00M4A mp42isom".str_repeat("\x00", $padBytes));

        return $this->actingAs($user)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'voice',
            'durationSec' => $seconds,
            'file' => new UploadedFile($path, 'voice.m4a', 'audio/mp4', null, true),
        ], ['Accept' => 'application/json']);
    }
}
