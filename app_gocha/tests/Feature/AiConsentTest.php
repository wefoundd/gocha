<?php

namespace Tests\Feature;

use App\Jobs\Ai\ProcessConversationAi;
use App\Jobs\Ai\PurgeAiDerivedData;
use App\Models\CatchUpBrief;
use App\Models\Message;
use App\Models\MessageTranscript;
use App\Models\User;
use App\Services\Ai\OpenAiCallResult;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiPipeline;
use App\Services\Ai\Pipeline\AiRefusedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * AI consent in one place (4-02, docs/design/ai-consent.md): the sender and
 * viewer rules across every AI path, consent versions and the re-ask, and
 * withdrawal. OpenAI is always faked.
 */
class AiConsentTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The shipped default, whatever a local .env says.
        config(['gocha.ai.consent.required_version' => 1]);
    }

    // ------------------------------------------------------------ versions

    public function test_each_feature_needs_the_consent_version_it_was_agreed_under(): void
    {
        $consent = app(AiConsent::class);
        $off = User::factory()->create();
        $first = User::factory()->aiEnabled()->create();
        $alwaysOn = User::factory()->aiAlwaysOn()->create();
        // On since before versions existed: counts as the first wording.
        $unversioned = User::factory()->create(['ai_features_enabled' => true]);

        $shipped = [AiConsent::TRANSLATION, AiConsent::CATCH_UP, AiConsent::ASSISTANT_CHAT, AiConsent::TRANSCRIPTION, AiConsent::BUSINESS_DRAFT];
        $new = [AiFeature::RETRIEVAL_INDEX, AiFeature::ATTENTION, AiFeature::SUGGESTED_REPLIES, 'a_feature_nobody_listed'];

        foreach ([...$shipped, ...$new] as $feature) {
            $this->assertFalse($consent->canTrigger($off, $feature), $feature);
            $this->assertFalse($consent->canProcessContentOf($off, $feature), $feature);
            $this->assertFalse($consent->canShowOutputTo($off, $feature), $feature);
            $this->assertFalse($consent->canTrigger(null, $feature), $feature);
            $this->assertTrue($consent->canTrigger($alwaysOn, $feature), $feature);
        }
        foreach ($shipped as $feature) {
            $this->assertTrue($consent->canTrigger($first, $feature), $feature);
            $this->assertTrue($consent->canTrigger($unversioned, $feature), $feature);
        }
        foreach ($new as $feature) {
            $this->assertFalse($consent->canProcessContentOf($first, $feature), $feature);
            $this->assertFalse($consent->canShowOutputTo($first, $feature), $feature);
            $this->assertFalse($consent->canTrigger($unversioned, $feature), $feature);
        }
    }

    public function test_the_gate_and_the_prompt_filter_apply_the_feature_version(): void
    {
        $this->enableAiPipeline();
        Http::fake();
        $first = User::factory()->aiEnabled()->create();
        $alwaysOn = User::factory()->aiAlwaysOn()->create();
        $call = fn () => new OpenAiCallResult([], 'gpt-4o-mini', 0, 0, 0);

        try {
            app(AiGate::class)->run(AiFeature::ATTENTION, $first, $call);
            $this->fail('The gate ran an always-on feature on the first consent wording.');
        } catch (AiRefusedException $e) {
            $this->assertSame(AiRefusedException::CONSENT, $e->reason);
        }
        $this->assertDatabaseCount('ai_usage_ledger', 0);

        app(AiGate::class)->run(AiFeature::ATTENTION, $alwaysOn, $call);
        app(AiGate::class)->run(AiFeature::CATCH_UP, $first, $call);
        $this->assertDatabaseCount('ai_usage_ledger', 2);

        // A prompt of an always-on feature leaves out the messages of people on the first wording.
        Queue::fake();
        $conversationId = $this->startAiConversation($first, $alwaysOn);
        $this->sendAiText($first, $conversationId, 'FROM-FIRST');
        $this->sendAiText($alwaysOn, $conversationId, 'FROM-ALWAYS-ON');
        $messages = Message::query()->with('sender')->where('conversation_id', $conversationId)->get();

        $consent = app(AiConsent::class);
        $this->assertSame(['FROM-ALWAYS-ON'], $consent->filterMessages($messages, AiFeature::ATTENTION)->pluck('body')->all());
        $this->assertCount(2, $consent->filterMessages($messages, AiConsent::CATCH_UP));
    }

    public function test_existing_users_are_asked_again_and_not_now_keeps_everything_working(): void
    {
        $alice = User::factory()->aiEnabled()->create(['terms_accepted_at' => now()])->fresh();
        $declined = User::factory()->create(['ai_consent_decided_at' => now()])->fresh();

        // Until the owner raises the required version nobody is asked anything.
        $this->actingAs($alice)->getJson('/api/me')
            ->assertJsonPath('user.aiConsent.requiredVersion', 1)
            ->assertJsonPath('user.aiConsent.version', 1)
            ->assertJsonPath('user.aiConsent.upToDate', true)
            ->assertJsonPath('user.aiConsent.reask', false);

        config(['gocha.ai.consent.required_version' => 2]);

        $this->actingAs($alice)->getJson('/api/me')
            ->assertJsonPath('user.aiFeaturesEnabled', true)
            ->assertJsonPath('user.aiConsent.enabled', true)
            ->assertJsonPath('user.aiConsent.version', 1)
            ->assertJsonPath('user.aiConsent.requiredVersion', 2)
            ->assertJsonPath('user.aiConsent.upToDate', false)
            ->assertJsonPath('user.aiConsent.reask', true);
        // Someone who has AI off is not shown the sheet.
        $this->actingAs($declined)->getJson('/api/me')
            ->assertJsonPath('user.aiConsent.enabled', false)
            ->assertJsonPath('user.aiConsent.reask', false);

        // "Not now": remembered, and what they agreed to keeps working.
        $this->actingAs($alice)->postJson('/api/profile/ai-consent/later')
            ->assertOk()
            ->assertJsonPath('user.aiFeaturesEnabled', true)
            ->assertJsonPath('user.aiConsent.version', 1)
            ->assertJsonPath('user.aiConsent.upToDate', false)
            ->assertJsonPath('user.aiConsent.reask', false);
        $consent = app(AiConsent::class);
        $this->assertTrue($consent->canTrigger($alice->fresh(), AiConsent::CATCH_UP));
        $this->assertFalse($consent->canTrigger($alice->fresh(), AiFeature::ATTENTION));
        $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->assertJsonMissingPath('aiFeaturesEnabled');

        // Agreeing later (from Settings) moves them to the new wording.
        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => true, 'version' => 2])
            ->assertOk()
            ->assertJsonPath('user.aiConsent.version', 2)
            ->assertJsonPath('user.aiConsent.upToDate', true)
            ->assertJsonPath('user.aiConsent.reask', false);
        $this->assertTrue($consent->canTrigger($alice->fresh(), AiFeature::ATTENTION));
        $this->assertNotNull($alice->fresh()->ai_consent_version_agreed_at);
    }

    public function test_the_recorded_version_is_the_wording_the_app_showed_and_never_more_than_required(): void
    {
        $alice = User::factory()->create();

        // Required is 1: an app claiming version 2 still records 1.
        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => true, 'version' => 2])
            ->assertJsonPath('user.aiConsent.version', 1);

        config(['gocha.ai.consent.required_version' => 2]);
        $bob = User::factory()->create();
        // An app from before 4-02 sends no version: it showed the first wording.
        $this->actingAs($bob)->postJson('/api/profile/ai-consent', ['enabled' => true])
            ->assertJsonPath('user.aiConsent.version', 1)
            ->assertJsonPath('user.aiConsent.reask', true);
        $this->actingAs($bob)->postJson('/api/profile/ai-consent', ['enabled' => true, 'version' => 2])
            ->assertJsonPath('user.aiConsent.version', 2);
        // A later tap from the old app does not lower it.
        $this->actingAs($bob)->postJson('/api/profile/ai-consent', ['enabled' => true])
            ->assertJsonPath('user.aiConsent.version', 2);

        // A required version above what this build has copy for is capped.
        config(['gocha.ai.consent.required_version' => 9]);
        $this->assertSame(2, app(AiConsent::class)->requiredVersion());
    }

    // ------------------------------------------------- sender and viewer rules

    public function test_a_sender_who_has_not_consented_is_left_out_of_every_ai_path(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        config(['gocha.transcription.enabled' => true]);
        $this->enableAiPipeline();
        $this->fakeEveryOpenAiCall();
        Queue::fake([ProcessConversationAi::class]);

        $declined = User::factory()->create(['language' => 'he']);
        $reader = User::factory()->aiAlwaysOn()->create(['language' => 'en']);
        $conversationId = $this->startAiConversation($declined, $reader);

        // Their text is not translated for a reader who did consent, and starts no pipeline job.
        $this->sendAiText($declined, $conversationId, 'שלום SECRET-TEXT');
        Queue::assertNothingPushed();
        $this->actingAs($reader)->getJson("/api/conversations/{$conversationId}/messages")
            ->assertJsonPath('messages.0.isTranslated', false);

        // Their voice note is not transcribed.
        $this->sendVoice($declined, $conversationId)->assertCreated()->assertJsonPath('message.transcript', null);
        $this->assertSame(0, MessageTranscript::query()->count());

        // Catch Up for the reader (sweep and pipeline) never contains their text.
        $this->sendAiText($reader, $conversationId, 'Reader says hello');
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        app(AiPipeline::class)->process($conversationId);

        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $reader->id]);
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $declined->id]);
        $this->assertDatabaseMissing('ai_usage_ledger', ['user_id' => $declined->id]);
        Http::assertNotSent(fn (Request $request) => str_contains((string) json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'SECRET-TEXT'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/audio/transcriptions'));
    }

    public function test_a_viewer_who_has_not_consented_gets_no_ai_output(): void
    {
        $this->fakeEveryOpenAiCall();
        Queue::fake([ProcessConversationAi::class]);
        $sender = User::factory()->aiEnabled()->create(['language' => 'he']);
        $viewer = User::factory()->create(['language' => 'en', 'ai_consent_decided_at' => now()]);
        $conversationId = $this->startAiConversation($sender, $viewer);
        $this->sendAiText($sender, $conversationId, 'שלום מה נשמע');

        // A translation and a brief that already exist (made for someone else, or before they turned AI off).
        $message = Message::query()->where('conversation_id', $conversationId)->firstOrFail();
        $message->forceFill(['metadata' => ['source_language' => 'he', 'translations' => ['en' => 'STORED-TRANSLATION']]])->save();
        CatchUpBrief::query()->create([
            'user_id' => $viewer->id, 'conversation_id' => $conversationId, 'summary' => 'STORED-SUMMARY',
            'attention' => [], 'plans' => [], 'priority' => 'low', 'source_message_id' => $message->id, 'generated_at' => now(),
        ]);
        MessageTranscript::query()->create(['message_id' => $message->id, 'status' => MessageTranscript::DONE, 'text' => 'STORED-TRANSCRIPT']);
        $message->forceFill(['type' => 'voice'])->save();

        $messages = $this->actingAs($viewer)->getJson("/api/conversations/{$conversationId}/messages")->assertOk();
        $messages->assertJsonPath('messages.0.isTranslated', false)
            ->assertJsonPath('messages.0.transcript.status', 'unavailable')
            ->assertJsonPath('messages.0.transcript.text', null);
        $list = $this->actingAs($viewer)->getJson('/api/conversations')->assertOk();
        $catchUp = $this->actingAs($viewer)->getJson('/api/catch-up')->assertOk()
            ->assertJsonPath('aiFeaturesEnabled', false)
            ->assertJsonPath('conversations', []);
        $this->actingAs($viewer)->postJson('/api/gocha-ai/chat', ['message' => 'Hi'])
            ->assertStatus(403)->assertJsonPath('code', 'AI_CONSENT_REQUIRED');

        foreach ([$messages, $list, $catchUp] as $response) {
            $this->assertStringNotContainsString('STORED-', $response->getContent());
        }
        // Nothing is generated for them either: the sweep writes the sender's brief only.
        $this->sendAiText($sender, $conversationId, 'עוד הודעה');
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $sender->id]);
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $viewer->id, 'summary' => 'STORED-SUMMARY']);
        Http::assertSentCount(1);

        // The same stored translation is shown to a viewer who did consent.
        $viewer->forceFill(['ai_features_enabled' => true, 'ai_consent_version' => 1])->save();
        $this->actingAs($viewer)->getJson("/api/conversations/{$conversationId}/messages")
            ->assertJsonPath('messages.0.transcript.text', 'STORED-TRANSCRIPT');
    }

    // ----------------------------------------------------------- withdrawal

    public function test_withdrawing_deletes_the_users_derived_data_and_can_run_again(): void
    {
        Queue::fake([ProcessConversationAi::class]);
        $alice = User::factory()->aiAlwaysOn()->create();
        $bob = User::factory()->aiEnabled()->create();
        $conversationId = $this->startAiConversation($alice, $bob);
        $this->sendAiText($alice, $conversationId, 'Hallo zusammen');
        $this->sendAiText($bob, $conversationId, 'Hello back');
        [$fromAlice, $fromBob] = Message::query()->where('conversation_id', $conversationId)->orderBy('id')->get()->all();
        $fromAlice->forceFill(['metadata' => ['source_language' => 'de', 'translations' => ['en' => 'Hello everyone']]])->save();
        $fromBob->forceFill(['metadata' => ['source_language' => 'en', 'translations' => ['de' => 'Hallo zurück']]])->save();
        MessageTranscript::query()->create(['message_id' => $fromAlice->id, 'status' => MessageTranscript::DONE, 'text' => 'Spoken by Alice']);
        foreach ([$alice, $bob] as $reader) {
            CatchUpBrief::query()->create([
                'user_id' => $reader->id, 'conversation_id' => $conversationId, 'summary' => 'They said hello.',
                'attention' => [], 'plans' => [], 'priority' => 'low', 'source_message_id' => $fromBob->id, 'generated_at' => now(),
            ]);
        }

        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('user.aiFeaturesEnabled', false)
            ->assertJsonPath('user.aiConsent.enabled', false)
            ->assertJsonPath('user.aiConsent.version', null);

        // Hers: gone. The message itself and its detected language stay.
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $alice->id]);
        $this->assertSame(['source_language' => 'de'], $fromAlice->fresh()->metadata);
        $transcript = MessageTranscript::query()->where('message_id', $fromAlice->id)->firstOrFail();
        $this->assertSame(MessageTranscript::UNAVAILABLE, $transcript->status);
        $this->assertNull($transcript->text);
        $this->assertNull($alice->fresh()->ai_consent_version);

        // Bob's: untouched. His existing brief is not rewritten.
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $bob->id, 'summary' => 'They said hello.']);
        $this->assertSame('Hallo zurück', $fromBob->fresh()->metadata['translations']['de']);

        // Safe to run again, with nothing left to delete.
        (new PurgeAiDerivedData((int) $alice->id))->handle();
        (new PurgeAiDerivedData((int) $alice->id))->handle();
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $bob->id]);
        $this->assertSame('Hallo zusammen', $fromAlice->fresh()->body);
    }

    public function test_the_deletion_is_queued_after_the_commit_and_carries_the_id_only(): void
    {
        Queue::fake();
        $alice = User::factory()->aiEnabled()->create();

        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();

        Queue::assertPushed(PurgeAiDerivedData::class, fn (PurgeAiDerivedData $job) => $job->userId === (int) $alice->id
            && array_keys(get_object_vars($job)) !== []
            && ! str_contains(serialize($job), 'App\\Models\\User'));
    }

    public function test_a_job_that_was_already_queued_does_nothing_for_someone_who_withdrew(): void
    {
        $this->enableAiPipeline();
        $this->fakeOpenAiBrief();
        Queue::fake([ProcessConversationAi::class]);
        $alice = User::factory()->aiEnabled()->create();
        $bob = User::factory()->aiEnabled()->create();
        $conversationId = $this->startAiConversation($alice, $bob);
        $this->sendAiText($alice, $conversationId, 'ALICE-BEFORE-WITHDRAWING');
        $this->sendAiText($bob, $conversationId, 'From Bob');
        Queue::assertPushed(ProcessConversationAi::class);

        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();

        // The pending job runs now: it asks again and leaves Alice out, as reader and as sender.
        app(AiPipeline::class)->process($conversationId);

        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $alice->id]);
        $this->assertDatabaseMissing('ai_usage_ledger', ['user_id' => $alice->id]);
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $bob->id]);
        Http::assertNotSent(fn (Request $request) => str_contains((string) json_encode($request->data()), 'ALICE-BEFORE-WITHDRAWING'));
    }

    public function test_a_brief_is_not_stored_when_consent_is_withdrawn_while_the_model_answers(): void
    {
        Queue::fake([ProcessConversationAi::class]);
        $alice = User::factory()->aiEnabled()->create();
        $bob = User::factory()->aiEnabled()->create();
        $conversationId = $this->startAiConversation($alice, $bob);
        $this->sendAiText($bob, $conversationId, 'From Bob');

        Http::fake(function () use ($alice) {
            // Alice turns AI off while OpenAI is still working on her brief.
            app(AiConsent::class)->withdraw($alice->fresh());

            return Http::response([
                'choices' => [['message' => ['content' => json_encode(['summary' => 'LATE', 'attention' => [], 'plans' => [], 'priority' => 'low'])]]],
            ], 200);
        });

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $alice->id]);
    }

    // -------------------------------------------------------------- helpers

    private function fakeEveryOpenAiCall(): void
    {
        Http::fake([
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'Spoken words', 'languages' => [['code' => 'en']]]),
            'api.openai.com/v1/chat/completions' => fn (Request $request) => Http::response([
                'choices' => [['message' => ['content' => json_encode(
                    str_contains($request->body(), 'You summarize one chat')
                        ? ['summary' => 'A short recap.', 'attention' => [], 'plans' => [], 'priority' => 'low']
                        : ['source' => 'he', 'text' => 'TRANSLATED'],
                )]]],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20],
            ]),
        ]);
    }

    private function sendVoice(User $user, int $conversationId)
    {
        $path = tempnam(sys_get_temp_dir(), 'gocha-test-');
        file_put_contents($path, "\x00\x00\x00\x1CftypM4A \x00\x00\x00\x00M4A mp42isom".str_repeat("\x00", 400));

        return $this->actingAs($user)->post("/api/conversations/{$conversationId}/messages", [
            'type' => 'voice',
            'durationSec' => 12,
            'file' => new UploadedFile($path, 'voice.m4a', 'audio/mp4', null, true),
        ], ['Accept' => 'application/json']);
    }
}
