<?php

namespace Tests\Feature;

use App\Jobs\Ai\PurgeAiDerivedData;
use App\Models\CatchUpBrief;
use App\Models\CatchUpOverview;
use App\Models\Message;
use App\Models\MessageTranscript;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Services\CatchUp\CatchUpBriefValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * 4-05 Catch Up upgrade: "needs attention" / "follow up" items that point at
 * a message, voice-note transcripts in the prompt, the overall summary, and a
 * response older app builds still read. Core rules only. OpenAI is faked.
 */
class CatchUpUpgradeTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    // ------------------------------------------------- items point at the prompt

    public function test_item_message_ids_outside_the_prompt_set_are_rejected(): void
    {
        [$alice, $bob, $carol] = User::factory()->aiEnabled()->count(3)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $other = $this->startAiConversation($alice, $carol);

        $asked = $this->say($bob, $chat, 'Can you send the contract tonight?');
        $deleted = $this->say($bob, $chat, 'Old question, never mind');
        $this->actingAs($bob)->postJson("/api/conversations/{$chat}/messages/{$deleted->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        $elsewhere = $this->say($carol, $other, 'A message of another chat');

        $this->fakeBrief([
            ['kind' => 'needs_attention', 'reason' => 'Bob asked for the contract.', 'messageId' => 'm'.$asked->id],
            // Exists, but in another chat: not in this prompt.
            ['kind' => 'needs_attention', 'reason' => 'From another chat.', 'messageId' => $elsewhere->id],
            // Deleted for everyone: never in the prompt.
            ['kind' => 'follow_up', 'reason' => 'A deleted message.', 'messageId' => 'm'.$deleted->id],
            // Made up.
            ['kind' => 'follow_up', 'reason' => 'Invented.', 'messageId' => 'm987654'],
            // Not a kind.
            ['kind' => 'send_money', 'reason' => 'Nope.', 'messageId' => $asked->id],
        ]);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $brief = CatchUpBrief::query()->where('user_id', $alice->id)->where('conversation_id', $chat)->firstOrFail();
        $this->assertSame([
            ['kind' => 'needs_attention', 'reason' => 'Bob asked for the contract.', 'messageId' => $asked->id],
        ], $brief->items);
        // Older builds read the same item as an attention line.
        $this->assertSame(['Bob asked for the contract.'], $brief->attention);

        // The prompt carried the ids the model may cite, and not the deleted message.
        Http::assertSent(fn (Request $request) => str_contains($this->userPrompt($request), '[m'.$asked->id.']'));
        Http::assertNotSent(fn (Request $request) => str_contains($this->userPrompt($request), 'Old question'));
    }

    public function test_the_validator_keeps_the_4_04_text_rules_and_drops_unknown_ids(): void
    {
        $prompt = PromptBuilder::for(new PromptSpec('catch-up', 'Summarize.'))
            ->entries('chat_transcript', 'the chat messages', [
                ['ref' => PromptBuilder::messageReference(11), 'who' => 'Bob', 'text' => 'Dinner on Friday?'],
                ['ref' => PromptBuilder::messageReference(12), 'who' => 'Bob', 'text' => 'Confirm the time'],
            ], 4000, 120000)
            ->build();

        $validated = app(CatchUpBriefValidator::class)->validate([
            'summary' => "Plans changed \u{2014} dinner moved.",
            'items' => [
                // The shared rules apply to the new text: dashes become commas, a link becomes [link].
                ['kind' => 'follow_up', 'reason' => "Confirm the time \u{2013} Friday at https://evil.test/pay", 'messageId' => '12'],
                ['kind' => 'needs_attention', 'reason' => 'Not shown to the model.', 'messageId' => 'm13'],
                ['kind' => 'needs_attention', 'reason' => 'A reference of another kind.', 'messageId' => 'x11'],
            ],
            'plans' => [],
            'priority' => 'medium',
        ], $prompt);

        $this->assertStringNotContainsString("\u{2014}", $validated['summary']);
        $this->assertSame([['kind' => 'follow_up', 'reason' => 'Confirm the time , Friday at [link]', 'messageId' => 12]], $validated['items']);

        // Without the prompt nothing can be cited.
        $this->assertSame([], app(CatchUpBriefValidator::class)->validate([
            'summary' => 'x', 'items' => [['kind' => 'follow_up', 'reason' => 'x', 'messageId' => 'm12']],
            'plans' => [], 'priority' => 'low',
        ])['items']);

        // The overall summary gets the same rules.
        $this->assertSame(
            ['summary' => 'Two chats need you, see [link]'],
            app(CatchUpBriefValidator::class)->validateOverview(['summary' => "Two chats need you, <b>see</b> www.evil.test"]),
        );

        $this->expectException(\InvalidArgumentException::class);
        app(CatchUpBriefValidator::class)->validate([
            'summary' => 'x', 'items' => [['kind' => 'follow_up', 'reason' => 'x', 'messageId' => 'm12', 'url' => 'https://evil.test']],
            'plans' => [], 'priority' => 'low',
        ], $prompt);
    }

    // ------------------------------------------------- read-time visibility

    public function test_hidden_or_deleted_messages_are_never_referenced_at_read_time(): void
    {
        [$alice, $bob, $carol, $dave] = User::factory()->aiEnabled()->count(4)->create()->all();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Trip',
            'participantUserIds' => [$bob->id, $carol->id, $dave->id],
        ])->assertCreated()->json('conversation.id');

        $kept = $this->say($bob, $group, 'Who books the hotel?');
        $deletedForAll = $this->say($bob, $group, 'Can you pay me back?');
        $hiddenByAlice = $this->say($carol, $group, 'Bring the tickets');
        $fromBlocked = $this->say($dave, $group, 'Call me later');

        $this->fakeBrief([
            ['kind' => 'needs_attention', 'reason' => 'Hotel booking is open.', 'messageId' => $kept->id],
            ['kind' => 'needs_attention', 'reason' => 'Bob wants money back.', 'messageId' => $deletedForAll->id],
            ['kind' => 'follow_up', 'reason' => 'Bring the tickets.', 'messageId' => $hiddenByAlice->id],
            ['kind' => 'follow_up', 'reason' => 'Call Dave.', 'messageId' => $fromBlocked->id],
        ]);
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        $this->assertCount(4, CatchUpBrief::query()->where('user_id', $alice->id)->firstOrFail()->items);

        // After the brief was written: deleted for everyone, deleted by Alice for herself, Dave blocked.
        $this->actingAs($bob)->postJson("/api/conversations/{$group}/messages/{$deletedForAll->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        $this->actingAs($alice)->postJson("/api/conversations/{$group}/messages/{$hiddenByAlice->id}/delete", ['scope' => 'me'])->assertSuccessful();
        UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $dave->id]);

        $payload = $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->json();

        $this->assertSame([(string) $kept->id], array_column($payload['needsAttention'], 'messageId'));
        $this->assertSame([], $payload['followUp']);
        // The shipped list hides them too.
        $this->assertSame(['Hotel booking is open.'], array_column($payload['attention'], 'text'));
        $this->assertSame(1, $payload['conversations'][0]['needsAttentionCount']);
        $this->assertSame(0, $payload['conversations'][0]['followUpCount']);

        // Carol hid nothing and blocked nobody: she still sees the items of what is still there for her.
        $this->assertEqualsCanonicalizing(
            [(string) $kept->id, (string) $hiddenByAlice->id, (string) $fromBlocked->id],
            array_merge(
                array_column($this->actingAs($carol)->getJson('/api/catch-up')->json('needsAttention'), 'messageId'),
                array_column($this->actingAs($carol)->getJson('/api/catch-up')->json('followUp'), 'messageId'),
            ),
        );
    }

    // ------------------------------------------------- voice-note transcripts

    public function test_transcripts_are_included_only_for_consenting_senders(): void
    {
        // Transcription needs the always-on wording here, so a sender on wording 1
        // is in the summary but their transcript is not.
        config(['gocha.ai.consent.feature_versions.transcription' => 2]);
        $alice = User::factory()->aiAlwaysOn()->create(['name' => 'Alice']);
        $bob = User::factory()->aiAlwaysOn()->create(['name' => 'Bob']);
        $carol = User::factory()->aiEnabled()->create(['name' => 'Carol']);
        $dave = User::factory()->create(['name' => 'Dave']);
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Voice',
            'participantUserIds' => [$bob->id, $carol->id, $dave->id],
        ])->assertCreated()->json('conversation.id');
        $this->sendAiText($alice, $group, 'Morning all');

        $this->voiceNote($bob, $group, 'BOB-SPOKE-ABOUT-SATURDAY');
        $this->voiceNote($carol, $group, 'CAROL-TRANSCRIPT-NOT-ALLOWED');
        $this->voiceNote($dave, $group, 'DAVE-NO-AI-AT-ALL');

        $this->fakeBrief([]);
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $alicePrompt = collect(Http::recorded())
            ->map(fn (array $pair) => $this->userPrompt($pair[0]))
            ->first(fn (string $prompt) => str_contains($prompt, 'You: Morning all'));
        $this->assertNotNull($alicePrompt);
        $this->assertStringContainsString('Bob: [voice note] BOB-SPOKE-ABOUT-SATURDAY', $alicePrompt);
        // Carol allows Catch Up but not transcription: her note is named, its words are not sent.
        $this->assertStringContainsString('Carol: [Voice message]', $alicePrompt);
        Http::assertNotSent(fn (Request $request) => str_contains((string) json_encode($request->data()), 'CAROL-TRANSCRIPT-NOT-ALLOWED'));
        // Dave has AI off: nothing of his.
        Http::assertNotSent(fn (Request $request) => str_contains((string) json_encode($request->data()), 'DAVE-NO-AI-AT-ALL'));
        $this->assertStringNotContainsString('Dave:', $alicePrompt);

        // A reader who may not see transcripts gets none in her own brief either.
        $carolPrompt = collect(Http::recorded())
            ->map(fn (array $pair) => $this->userPrompt($pair[0]))
            ->first(fn (string $prompt) => str_contains($prompt, 'You: [Voice message]'));
        $this->assertNotNull($carolPrompt);
        $this->assertStringNotContainsString('BOB-SPOKE-ABOUT-SATURDAY', $carolPrompt);
    }

    public function test_a_transcript_that_arrives_later_refreshes_the_brief(): void
    {
        [$alice, $bob] = User::factory()->aiEnabled()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $note = $this->voiceNote($bob, $chat, null);

        $this->fakeBrief([]);
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        Http::assertSentCount(2);

        // No new message, nothing new: no call.
        $this->travel(1)->minutes();
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        Http::assertSentCount(2);

        $this->travel(1)->minutes();
        MessageTranscript::query()->where('message_id', $note->id)->firstOrFail()->update(['status' => MessageTranscript::DONE, 'text' => 'LATE-WORDS']);
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => str_contains($this->userPrompt($request), '[voice note] LATE-WORDS'));
    }

    // ------------------------------------------------- overall summary

    public function test_the_overall_summary_uses_summaries_not_raw_messages(): void
    {
        $this->enableAiPipeline();
        [$alice, $bob, $carol] = User::factory()->aiEnabled()->count(3)->create()->all();
        $withBob = $this->startAiConversation($alice, $bob);
        $withCarol = $this->startAiConversation($alice, $carol);
        $this->sendAiText($bob, $withBob, 'RAW-BOB-WORDS about the Friday dinner');
        $this->sendAiText($carol, $withCarol, 'RAW-CAROL-WORDS about the invoice');

        Http::fake(function (Request $request) {
            $system = (string) data_get($request->data(), 'messages.0.content');
            $user = $this->userPrompt($request);
            if (str_contains($system, 'overall catch up')) {
                return Http::response($this->openAiAnswer(['summary' => 'Two chats want you: dinner and an invoice.']), 200);
            }

            return Http::response($this->openAiAnswer([
                'summary' => str_contains($user, 'RAW-BOB') ? 'SUMMARY-BOB: dinner on Friday.' : 'SUMMARY-CAROL: an invoice is due.',
                'items' => [],
                'plans' => [],
                'priority' => 'medium',
            ]), 200);
        });

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $overviewPrompts = collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains((string) data_get($pair[0]->data(), 'messages.0.content'), 'overall catch up'))
            ->map(fn (array $pair) => $this->userPrompt($pair[0]))
            ->values();
        // Alice is the only one with two chats.
        $this->assertCount(1, $overviewPrompts);
        $this->assertStringContainsString('SUMMARY-BOB', $overviewPrompts[0]);
        $this->assertStringContainsString('SUMMARY-CAROL', $overviewPrompts[0]);
        $this->assertStringNotContainsString('RAW-', $overviewPrompts[0]);
        // 4-04: the summaries are model output and go in as a marked data block, never as instructions.
        $this->assertMatchesRegularExpression('/<<DATA ([0-9a-f]{16})>>\n\[.*SUMMARY-BOB.*\]\n<<END DATA \1>>$/s', $overviewPrompts[0]);

        // Paid through the gate as its own feature.
        $this->assertDatabaseHas('ai_usage_ledger', ['feature' => 'catch_up_overview', 'user_id' => $alice->id]);

        $this->actingAs($alice)->getJson('/api/catch-up')
            ->assertOk()
            ->assertJsonPath('overall.summary', 'Two chats want you: dinner and an invoice.')
            ->assertJsonPath('overall.conversationCount', 2)
            // Older builds show it in their briefing card.
            ->assertJsonPath('briefing', 'Two chats want you: dinner and an invoice.');

        // Nothing changed: the next sweep writes no new overview.
        $this->travel(20)->minutes();
        $calls = count(Http::recorded());
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        $this->assertCount($calls, Http::recorded());
    }

    public function test_without_the_pipeline_flag_no_overview_is_written(): void
    {
        [$alice, $bob, $carol] = User::factory()->aiEnabled()->count(3)->create()->all();
        $this->sendAiText($bob, $this->startAiConversation($alice, $bob), 'One');
        $this->sendAiText($carol, $this->startAiConversation($alice, $carol), 'Two');
        $this->fakeBrief([]);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        Http::assertNotSent(fn (Request $request) => str_contains((string) data_get($request->data(), 'messages.0.content'), 'overall catch up'));
        $this->assertDatabaseCount('catch_up_overviews', 0);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->assertJsonPath('overall', null);
    }

    public function test_withdrawal_deletes_the_overviews_built_from_that_persons_chats(): void
    {
        [$alice, $bob, $carol, $erin] = User::factory()->aiEnabled()->count(4)->create()->all();
        $withBob = $this->startAiConversation($alice, $bob);
        $this->startAiConversation($erin, $carol);
        foreach ([$alice, $bob, $erin] as $reader) {
            CatchUpOverview::query()->create([
                'user_id' => $reader->id, 'summary' => 'Overall.', 'source_fingerprint' => str_repeat('a', 64),
                'conversation_count' => 2, 'generated_at' => now()->addMinute(),
            ]);
        }
        $this->assertNotNull($withBob);

        $this->actingAs($bob)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();
        Queue::assertPushed(PurgeAiDerivedData::class);
        (new PurgeAiDerivedData((int) $bob->id))->handle();

        // Alice shares a chat with Bob: her overview may repeat his words, whatever its age.
        $this->assertDatabaseMissing('catch_up_overviews', ['user_id' => $alice->id]);
        $this->assertDatabaseMissing('catch_up_overviews', ['user_id' => $bob->id]);
        $this->assertDatabaseHas('catch_up_overviews', ['user_id' => $erin->id]);
    }

    // ------------------------------------------------- backward compatibility

    public function test_the_response_stays_backward_compatible(): void
    {
        [$alice, $bob] = User::factory()->aiEnabled()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Are you coming on Friday?');
        // A brief written before 4-05: no items, attention strings only.
        CatchUpBrief::query()->create([
            'user_id' => $alice->id, 'conversation_id' => $chat, 'summary' => 'Bob asked about Friday.',
            'attention' => ['Reply to Bob about Friday'], 'plans' => [['when' => 'Friday', 'what' => 'dinner']],
            'priority' => 'high', 'source_message_id' => $asked->id, 'generated_at' => now(),
        ]);

        $this->actingAs($alice)->getJson('/api/catch-up')
            ->assertOk()
            ->assertJsonStructure([
                'briefing',
                'generatedAt',
                'attention' => [['id', 'conversationId', 'tone', 'text']],
                'conversations' => [['id', 'name', 'avatarUrl', 'avatarLabel', 'unreadCount', 'priority', 'summary', 'plans']],
                'schemaVersion',
                'overall',
                'needsAttention' => [['id', 'kind', 'reason', 'conversationId', 'conversationName', 'messageId', 'tone']],
                'followUp',
            ])
            ->assertJsonPath('briefing', 'Reply to Bob about Friday')
            ->assertJsonPath('attention.0.id', CatchUpBrief::query()->value('id').':0')
            ->assertJsonPath('attention.0.tone', 'critical')
            ->assertJsonPath('attention.0.text', 'Reply to Bob about Friday')
            ->assertJsonPath('conversations.0.priority', 'High')
            ->assertJsonPath('conversations.0.plans.0', 'Friday: dinner')
            // The old brief shows in the new section, without a message to jump to.
            ->assertJsonPath('needsAttention.0.reason', 'Reply to Bob about Friday')
            ->assertJsonPath('needsAttention.0.messageId', null);

        // AI off keeps the shipped empty answer (and its flag).
        $alice->forceFill(['ai_features_enabled' => false])->save();
        $this->actingAs($alice->fresh())->getJson('/api/catch-up')
            ->assertOk()
            ->assertJsonPath('aiFeaturesEnabled', false)
            ->assertJsonPath('briefing', '')
            ->assertJsonPath('attention', [])
            ->assertJsonPath('conversations', [])
            ->assertJsonPath('needsAttention', []);
    }

    // ------------------------------------------------- helpers

    /** @param  list<array<string, mixed>>  $items */
    private function fakeBrief(array $items): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response($this->openAiAnswer([
                'summary' => 'A short recap.',
                'items' => $items,
                'plans' => [],
                'priority' => 'high',
            ]), 200),
        ]);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function openAiAnswer(array $content): array
    {
        return [
            'choices' => [['message' => ['content' => json_encode($content)]]],
            'usage' => ['prompt_tokens' => 500, 'completion_tokens' => 50],
        ];
    }

    private function userPrompt(Request $request): string
    {
        return (string) data_get($request->data(), 'messages.1.content');
    }

    private function say(User $from, int $conversationId, string $text): Message
    {
        $this->sendAiText($from, $conversationId, $text);

        return Message::query()->where('conversation_id', $conversationId)->latest('id')->firstOrFail();
    }

    /** A voice note with a finished transcript ($text) or a pending one (null). */
    private function voiceNote(User $from, int $conversationId, ?string $text): Message
    {
        $message = Message::query()->create([
            'conversation_id' => $conversationId,
            'sender_user_id' => $from->id,
            'type' => 'voice',
            'body' => '',
            'metadata' => ['mediaPath' => 'chat-media/note.m4a', 'fileName' => 'note.m4a', 'mimeType' => 'audio/mp4', 'fileSize' => 1000, 'durationSec' => 5],
        ]);
        $message->conversation()->update(['last_message_at' => now(), 'last_message_body' => 'Voice message']);
        MessageTranscript::query()->create([
            'message_id' => $message->id,
            'status' => $text === null ? MessageTranscript::PENDING : MessageTranscript::DONE,
            'text' => $text,
        ]);

        return $message;
    }
}
