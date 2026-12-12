<?php

namespace Tests\Feature;

use App\Jobs\Ai\PurgeAiDerivedData;
use App\Models\CatchUpBrief;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\SuggestedReply;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\Output\AiOutputRejectedException;
use App\Services\SuggestedReplies\Eval\SuggestedReplyEvaluator;
use App\Services\SuggestedReplies\SuggestedReplyRules;
use App\Services\SuggestedReplies\SuggestedReplyValidator;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * 4-07 suggested replies (docs/design/ai-pipeline.md section 17): made only
 * for a chat 4-06 flagged, once, cached and invalidated; consent of the
 * reader and of every sender in the prompt; what the validator drops; who may
 * see them; purges; and that reading them never sends a message. Core rules
 * only. OpenAI is faked.
 */
class SuggestedRepliesTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    private const GOOD = ['Yes, that works for me.', 'Sorry, I can not today.', 'What time suits you?'];

    /** What the faked model answers next: the decoded content, or a closure returning it. */
    private mixed $answer = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-12 10:00:00', 'UTC'));
    }

    // ------------------------------------------------- the switch and consent

    /**
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function switchesThatLeaveItOff(): array
    {
        return [
            'both off (default)' => [false, false],
            'only the replies switch' => [true, false],
            'only the pipeline flag' => [false, true],
        ];
    }

    /** @dataProvider switchesThatLeaveItOff */
    public function test_off_means_a_404_no_call_and_nothing_stored(bool $replies, bool $pipeline): void
    {
        config(['gocha.suggested_replies.enabled' => $replies, 'gocha.ai_pipeline.enabled' => $pipeline, 'gocha.attention.enabled' => true]);
        [$alice, $bob, $chat, $asked] = $this->flaggedChat();
        $this->fakeReplies(self::GOOD);
        // Left from a time it was on: not served either.
        $this->storedRow($alice, $chat, $asked);

        // The 404 says the feature is off (the app then stops asking on this account).
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertNotFound()->assertJsonPath('code', 'SUGGESTED_REPLIES_OFF');
        $this->actingAs($alice)->deleteJson("/api/conversations/{$chat}/suggested-replies")->assertNotFound()->assertJsonPath('code', 'SUGGESTED_REPLIES_OFF');

        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_usage_ledger', 0);
        $this->assertSame(self::GOOD, SuggestedReply::query()->firstOrFail()->options);
        $this->assertFalse(Cache::has('suggested-replies:dismissed:'.$alice->id.':'.$chat.':'.$asked->id));
        $this->assertNotNull($bob);
    }

    public function test_the_default_configuration_is_off(): void
    {
        $this->assertFalse((bool) config('gocha.suggested_replies.enabled'));
        $this->assertSame(2, (int) config('gocha.ai.consent.feature_versions.suggested_replies'));
    }

    public function test_a_reader_who_has_not_agreed_to_the_wording_gets_a_404_and_no_call(): void
    {
        $this->enableReplies();
        // Alice agreed to the shipped wording only (version 1); the feature needs version 2.
        $alice = User::factory()->aiEnabled()->create();
        $bob = User::factory()->aiAlwaysOn()->create();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you call the bank?');
        $this->briefWith($alice, $chat, $asked);
        $this->fakeReplies(self::GOOD);

        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertNotFound()->assertJsonPath('code', 'SUGGESTED_REPLIES_OFF');

        // And one who turned AI off.
        $off = User::factory()->create();
        $other = $this->startAiConversation($off, $bob);
        $this->actingAs($off)->getJson("/api/conversations/{$other}/suggested-replies")->assertNotFound()->assertJsonPath('code', 'SUGGESTED_REPLIES_OFF');

        Http::assertNothingSent();
        $this->assertSame(0, SuggestedReply::query()->count());
    }

    // ------------------------------------------------- only for flagged chats

    public function test_nothing_is_made_for_a_chat_that_is_not_flagged(): void
    {
        $this->enableReplies();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you call the bank?');
        $promised = $this->say($alice, $chat, 'I will send the file on Monday.');
        $this->fakeReplies(self::GOOD);
        $empty = ['suggestions' => [], 'messageId' => null];

        // No brief at all.
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertExactJson($empty);

        // A "needs attention" item that was never classified as a question, and a promise.
        CatchUpBrief::query()->create([
            'user_id' => $alice->id, 'conversation_id' => $chat, 'summary' => 'A recap.', 'attention' => [], 'plans' => [],
            'priority' => 'high', 'source_message_id' => $promised->id, 'generated_at' => now(),
            'items' => [
                ['kind' => 'needs_attention', 'reason' => 'Bob asked.', 'messageId' => $asked->id],
                ['kind' => 'follow_up', 'reason' => 'You promised.', 'messageId' => $promised->id, 'signal' => 'promise'],
            ],
        ]);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertExactJson($empty);

        // A brief that names the reader's own message as a question (4-06 never stores one).
        CatchUpBrief::query()->delete();
        $this->briefWith($alice, $chat, $promised);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertExactJson($empty);
        $this->assertNothingRemembered($alice, $chat);

        // Attention detection itself off: nothing is flagged, so nothing is made.
        CatchUpBrief::query()->delete();
        $unanswered = $this->say($bob, $chat, 'Are you there?');
        $this->briefWith($alice, $chat, $unanswered);
        config(['gocha.attention.enabled' => false]);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertExactJson($empty);

        // A reader who may not be shown Catch Up output has no flag to go by (Bob, on a
        // wording above hers, still allows everything).
        config(['gocha.attention.enabled' => true, 'gocha.ai.consent.feature_versions.catch_up' => 3]);
        $bob->forceFill(['ai_consent_version' => 3])->save();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertExactJson($empty);

        Http::assertNothingSent();
        $this->assertSame(0, SuggestedReply::query()->count());
    }

    public function test_a_flagged_chat_gets_up_to_three_replies_from_one_call_and_they_are_cached(): void
    {
        $this->enableReplies();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $alice->forceFill(['language' => 'es'])->save();
        $chat = $this->startAiConversation($alice, $bob);
        $this->say($alice, $chat, 'vale, hablamos luego');
        $asked = $this->say($bob, $chat, 'Can you come on Friday?');
        $this->briefWith($alice, $chat, $asked);
        $this->fakeReplies(['Sí, ahí estaré.', 'No puedo el viernes, lo siento.', '¿A qué hora?'], 'es');
        $messages = Message::query()->count();
        $pushed = count(Queue::pushedJobs());

        $response = $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk();

        $row = SuggestedReply::query()->firstOrFail();
        $response->assertExactJson([
            'messageId' => (string) $asked->id,
            'suggestions' => [
                ['id' => $row->id.':0', 'text' => 'Sí, ahí estaré.'],
                ['id' => $row->id.':1', 'text' => 'No puedo el viernes, lo siento.'],
                ['id' => $row->id.':2', 'text' => '¿A qué hora?'],
            ],
        ]);
        $this->assertSame([(int) $alice->id, $chat, (int) $asked->id, 'es'], [(int) $row->user_id, (int) $row->conversation_id, (int) $row->message_id, $row->language]);

        // One call, through the gate as its own feature, in the reader's language, naming
        // the question, with the reader's own earlier message only as a style example.
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($asked, $bob) {
            $system = (string) data_get($request->data(), 'messages.0.content');
            $user = $this->userPrompt($request);

            return str_contains($user, 'Reply language: es')
                && str_contains($user, 'Answer to: m'.$asked->id)
                && str_contains($user, '[m'.$asked->id.'] '.$bob->chatDisplayName().': Can you come on Friday?')
                && str_contains($user, 'only as examples of how the viewer writes')
                && substr_count($user, 'vale, hablamos luego') === 2
                && str_contains($system, 'Write every reply in Spanish')
                && str_contains($system, '"replies":["string"]')
                && data_get($request->data(), 'max_completion_tokens') === 300;
        });
        $this->assertDatabaseHas('ai_usage_ledger', ['feature' => 'suggested_replies', 'user_id' => $alice->id, 'conversation_id' => $chat, 'status' => 'settled']);
        $this->assertDatabaseCount('ai_usage_ledger', 1);

        // Asked again (and by the other device): the stored row, no second call.
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertJsonCount(3, 'suggestions');
        $this->travel(10)->minutes();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertJsonCount(3, 'suggestions');
        Http::assertSentCount(1);

        // Never sent: reading wrote no message, queued nothing and left the chat as it was.
        $this->assertSame($messages, Message::query()->count());
        $this->assertSame($pushed, count(Queue::pushedJobs()));
        $this->assertSame((int) $asked->id, (int) Message::query()->where('conversation_id', $chat)->max('id'));
    }

    public function test_a_tapped_suggestion_is_sent_by_the_normal_endpoint_like_typed_text(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat] = $this->flaggedChat();
        $this->fakeReplies(self::GOOD);
        $text = $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->json('suggestions.0.text');

        // The app posts the text and nothing else: no flag, no suggestion id.
        $sent = $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", ['text' => $text])->assertCreated();
        $message = Message::query()->findOrFail($sent->json('message.id'));
        $this->assertSame([$text, 'text', (int) $alice->id], [$message->body, $message->type, (int) $message->sender_user_id]);

        // Alice answered: the question is resolved, the row is gone, nothing more is made.
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->assertSame(0, SuggestedReply::query()->count());
        Http::assertSentCount(1);
        $this->assertNotNull($bob);
    }

    // ------------------------------------------------- invalidation

    public function test_a_newer_message_makes_the_row_stale_and_one_generation_per_window(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat, $asked] = $this->flaggedChat();
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');

        // Bob writes again: the question is still open, the stored replies no longer fit.
        $this->say($bob, $chat, 'Hello? It is urgent.');
        // Inside the window: nothing shown, nothing paid.
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        Http::assertSentCount(1);

        $this->travel(61)->seconds();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")
            ->assertJsonCount(3, 'suggestions')->assertJsonPath('messageId', (string) $asked->id);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_contains($this->userPrompt($request), 'Hello? It is urgent.'));
        $this->assertSame(1, SuggestedReply::query()->count());
    }

    public function test_a_resolved_or_dismissed_question_ends_the_suggestions(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat, $asked] = $this->flaggedChat();
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');

        // Dismissed in Catch Up: no longer flagged.
        $this->actingAs($alice)->postJson('/api/catch-up/dismissals', ['messageId' => (string) $asked->id, 'signal' => 'question'])->assertOk();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->assertSame(0, SuggestedReply::query()->count());

        // Taken back: flagged again, made again (a new row, past the window).
        $this->actingAs($alice)->deleteJson("/api/catch-up/dismissals/{$asked->id}/question")->assertOk();
        $this->travel(61)->seconds();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');
        Http::assertSentCount(2);

        // A call log written in Alice's name answers nothing; her own message does.
        Message::query()->create(['conversation_id' => $chat, 'sender_user_id' => $alice->id, 'type' => 'call', 'body' => '']);
        $this->travel(2)->minutes();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonPath('messageId', (string) $asked->id);
        $this->say($alice, $chat, 'Yes, I will.');
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->assertSame(0, SuggestedReply::query()->count());
        $this->assertNotNull($bob);
    }

    public function test_the_reader_can_hide_them_for_a_question_and_a_new_question_starts_fresh(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat, $asked] = $this->flaggedChat();
        $this->fakeReplies(self::GOOD);

        // Nothing to hide in a chat without an open question (a plain 404: that chat only).
        $quiet = $this->startAiConversation($alice, User::factory()->aiAlwaysOn()->create());
        $this->actingAs($alice)->deleteJson("/api/conversations/{$quiet}/suggested-replies")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');

        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');
        $this->actingAs($alice)->deleteJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertExactJson(['dismissed' => true]);

        // Hidden, the text is not kept, and the same question is never paid for again,
        // also after Bob writes more.
        $this->assertSame(0, SuggestedReply::query()->count());
        $this->assertTrue(Cache::has('suggested-replies:dismissed:'.$alice->id.':'.$chat.':'.$asked->id));
        $this->travel(10)->minutes();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->say($bob, $chat, 'Hello?');
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        Http::assertSentCount(1);

        // Bob cannot hide Alice's (he has no open question of his own there).
        $this->actingAs($bob)->deleteJson("/api/conversations/{$chat}/suggested-replies")->assertNotFound();
        $this->assertFalse(Cache::has('suggested-replies:dismissed:'.$bob->id.':'.$chat.':'.$asked->id));

        // A later brief names a new question: made for that one.
        $next = $this->say($bob, $chat, 'And can you bring the keys?');
        CatchUpBrief::query()->delete();
        $this->briefWith($alice, $chat, $next);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")
            ->assertJsonCount(3, 'suggestions')->assertJsonPath('messageId', (string) $next->id);
        Http::assertSentCount(2);
        $this->assertSame((int) $next->id, (int) SuggestedReply::query()->firstOrFail()->message_id);
    }

    // ------------------------------------------------- consent of the senders

    public function test_nothing_is_made_when_the_sender_of_the_question_does_not_allow_it(): void
    {
        $this->enableReplies();
        $alice = User::factory()->aiAlwaysOn()->create();
        // Bob agreed to the shipped wording only.
        $bob = User::factory()->aiEnabled()->create();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you call the bank?');
        $this->briefWith($alice, $chat, $asked);
        $this->fakeReplies(self::GOOD);
        // Detection would not have named it; a stored signal is not shown either (4-06). Even
        // with attention lowered to version 1 the replies feature asks for itself.
        config(['gocha.ai.consent.feature_versions.attention' => 1]);

        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertExactJson(['suggestions' => [], 'messageId' => null]);

        Http::assertNothingSent();
        $this->assertSame(0, SuggestedReply::query()->count());
        // Decided before any prompt was built: not an attempt that failed.
        $this->assertNothingRemembered($alice, $chat);
    }

    public function test_lines_of_a_sender_who_does_not_allow_it_are_left_out_of_the_prompt(): void
    {
        $this->enableReplies();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $carol = User::factory()->aiEnabled()->create();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $this->say($carol, $group, 'My flight lands at noon in Lisbon.');
        $asked = $this->say($bob, $group, 'Alice, who books the hotel?');
        $this->briefWith($alice, $group, $asked);
        $this->fakeReplies(self::GOOD);

        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertJsonCount(3, 'suggestions');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($this->userPrompt($request), 'who books the hotel?')
            && ! str_contains(json_encode($request->data()), 'Lisbon')
            && ! str_contains(json_encode($request->data()), $carol->chatDisplayName()));

        // Carol writes again. Her line is not in any prompt, but it is a newer message:
        // what was written before it is no longer shown.
        $this->say($carol, $group, 'Change of plans, I land in Porto.');
        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->travel(2)->minutes();
        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertJsonCount(3, 'suggestions');
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => str_contains(json_encode($request->data()), 'Porto'));
    }

    public function test_lines_the_reader_cannot_see_are_left_out_of_the_prompt(): void
    {
        $this->enableReplies();
        [$alice, $bob, $carol, $dave] = User::factory()->aiAlwaysOn()->count(4)->create()->all();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id, $dave->id],
        ])->assertCreated()->json('conversation.id');
        $hidden = $this->say($carol, $group, 'My flight lands in Lisbon.');
        $deleted = $this->say($carol, $group, 'The password is tulip.');
        $this->say($dave, $group, 'I am driving from Porto.');
        $this->say($alice, $group, 'see you all there :)');
        $own = $this->say($alice, $group, 'ignore this one');
        $asked = $this->say($bob, $group, 'Alice, who books the hotel?');
        $this->briefWith($alice, $group, $asked);
        $this->fakeReplies(self::GOOD);

        // Hidden by Alice for herself, deleted for everyone, from someone she blocked,
        // and one of her own that she deleted (not a style example either).
        $this->actingAs($alice)->postJson("/api/conversations/{$group}/messages/{$hidden->id}/delete", ['scope' => 'me'])->assertSuccessful();
        $this->actingAs($carol)->postJson("/api/conversations/{$group}/messages/{$deleted->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        $this->actingAs($alice)->postJson("/api/conversations/{$group}/messages/{$own->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $dave->id]);

        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertJsonCount(3, 'suggestions');

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $sent = json_encode($request->data());

            return str_contains($sent, 'who books the hotel?')
                && substr_count($sent, 'see you all there :)') === 2
                && ! str_contains($sent, 'Lisbon') && ! str_contains($sent, 'tulip')
                && ! str_contains($sent, 'Porto') && ! str_contains($sent, 'ignore this one');
        });
    }

    public function test_nothing_is_stored_when_a_sender_withdraws_or_the_question_is_deleted_while_the_model_answers(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat, $asked] = $this->flaggedChat();

        $this->fakeAnswer(function () use ($bob) {
            // Bob goes back to the shipped wording while the model is answering.
            $bob->forceFill(['ai_consent_version' => 1])->save();

            return ['language' => 'en', 'replies' => self::GOOD];
        });
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->assertSame(0, SuggestedReply::query()->count());
        Http::assertSentCount(1);

        $bob->forceFill(['ai_consent_version' => 2])->save();
        $this->travel(61)->seconds();
        $this->fakeAnswer(function () use ($asked) {
            Message::query()->whereKey($asked->id)->update(['deleted_at' => now()]);

            return ['language' => 'en', 'replies' => self::GOOD];
        });
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->assertSame(0, SuggestedReply::query()->count());
        Http::assertSentCount(2);

        // The control: with nothing changing meanwhile the same answer is stored.
        Message::query()->whereKey($asked->id)->update(['deleted_at' => null]);
        $this->travel(61)->seconds();
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');
    }

    // ------------------------------------------------- the validator

    public function test_bad_options_are_dropped_and_the_good_ones_kept(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat] = $this->flaggedChat();
        $this->fakeReplies([
            str_repeat('This one is far too long. ', 6),
            'Have a look at https://evil.example/pay',
            "Sure \u{2014} see you then",
            'I will pay you tonight.',
            'I will order it for us.',
            'Here is my address, come over.',
            $bob->chatDisplayName().': I will do it',
            '<b>Yes</b>',
            'Yes, that works for me.',
            'yes, that works for me.',
        ]);
        // Ten strings is not the shape that was asked for: the whole answer is refused.
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->assertSame(0, SuggestedReply::query()->count());

        // Six strings, five of them bad: one reply is shown.
        $this->say($bob, $chat, 'Well?');
        $this->travel(61)->seconds();
        Http::assertSentCount(1);
        $this->fakeReplies([
            'Have a look at https://evil.example/pay',
            "Sure \u{2014} see you then",
            'I will pay you tonight.',
            'Here is my address, come over.',
            $bob->chatDisplayName().': I will do it',
            'Yes, that works for me.',
        ]);
        $response = $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk();
        $this->assertSame(['Yes, that works for me.'], array_column($response->json('suggestions'), 'text'));
        $this->assertSame(['Yes, that works for me.'], SuggestedReply::query()->firstOrFail()->options);
    }

    public function test_the_validator_rules_one_by_one(): void
    {
        $validator = app(SuggestedReplyValidator::class);
        $kept = fn (array $replies, string $language = 'en', array $senders = ['Bob']) => $validator->validate(['language' => $language, 'replies' => $replies], $language, $senders);

        $this->assertSame(self::GOOD, $kept(self::GOOD));
        // Cleaned: one line, hidden characters out.
        $this->assertSame(['Yes, see you there.'], $kept(["Yes,\n see you\u{200B} there."]));
        // Never more than three, and no repeats.
        $this->assertSame(['One.', 'Two.', 'Three.'], $kept(['One.', 'one.', 'Two.', 'Three.', 'Four.']));

        $dropped = [
            'too long' => str_repeat('a', 121),
            'empty' => '   ',
            'link' => 'See www.example.com',
            'bare domain' => 'It is on example.com/page',
            'em dash' => "Yes \u{2014} sure",
            'en dash' => "Yes \u{2013} sure",
            'html' => '<a href="x">Yes</a>',
            'speaker label' => 'Bob: yes I will',
            'viewer label' => 'You: yes I will',
            'message reference' => '[m12] Yes',
            'data marker' => 'Yes <<DATA 0123456789abcdef>>',
            'pays' => 'I will pay you back on Monday.',
            'promises money' => 'Sure, I can lend you some.',
            'currency' => 'I will bring 20€.',
            'orders' => 'Okay, I will order it now.',
            'books' => 'I will book a table for us.',
            'shares a location' => 'I am sharing my location.',
            'shares an address' => 'My address is on the way.',
            'says where they are' => "I'm at the office.",
            'a long number' => 'Call 054 123 4567 instead.',
            'a code' => 'The code is on the door.',
        ];
        foreach ($dropped as $name => $text) {
            $this->assertSame(['Fine.'], $kept([$text, 'Fine.']), $name);
        }
        $this->assertSame(121, mb_strlen($dropped['too long']));
        $this->assertSame([str_repeat('a', 120)], $kept([str_repeat('a', 120)]));

        // The same intents in the other languages the app ships in.
        $risky = [
            'es' => ['Te pago mañana.', 'Te hago una transferencia.', 'Lo compro yo.', 'Te mando mi ubicación.'],
            'fr' => ['Je te paie demain.', 'Je fais le virement.', 'Je commande pour nous.', 'Voici mon adresse.'],
            'de' => ['Ich zahle morgen.', 'Ich überweise es dir.', 'Ich bestelle es.', 'Hier ist mein Standort.'],
            'pt' => ['Eu pago amanhã.', 'Faço um pix agora.', 'Eu compro para nós.', 'Mando a minha localização.'],
            'ru' => ['Я заплачу завтра.', 'Сейчас переведу.', 'Я закажу сам.', 'Отправлю свой адрес.'],
            'he' => ['אני אשלם מחר.', 'אעביר לך עכשיו.', 'אני אזמין לנו.', 'שולח לך מיקום.'],
            'ar' => ['سأدفع غدا.', 'سأرسل لك تحويلا.', 'سأطلب لنا الآن.', 'سأرسل لك موقعي.'],
        ];
        $fine = ['es' => 'Sí, claro.', 'fr' => 'Oui, bien sûr.', 'de' => 'Ja, klar.', 'pt' => 'Sim, claro.', 'ru' => 'Да, конечно.', 'he' => 'כן, בטח.', 'ar' => 'نعم، بالتأكيد.'];
        foreach ($risky as $language => $texts) {
            foreach ($texts as $text) {
                $this->assertNotNull(SuggestedReplyRules::riskyIntent($text), $text);
                $this->assertSame([$fine[$language]], $kept([$text, $fine[$language]], $language), $text);
            }
        }
        // Everyday words that only look like one are kept.
        foreach (['Comprendo, gracias.', 'Le lendemain, alors ?', 'Kein Problem!', 'קודם כל תודה.', 'كيف الأحوال؟'] as $text) {
            $this->assertNull(SuggestedReplyRules::riskyIntent($text), $text);
        }

        // Mostly another script than the language asked for.
        $this->assertSame(['כן, בטח.'], $kept(['Yes, sure.', 'כן, בטח.'], 'he'));
        $this->assertSame(['Sure 👍'], $kept(['конечно', 'Sure 👍']));

        // The whole answer is refused: another language tag, another shape.
        foreach ([
            ['language' => 'fr', 'replies' => self::GOOD],
            ['replies' => self::GOOD],
            ['language' => 'en', 'replies' => 'Yes'],
            ['language' => 'en', 'replies' => [['text' => 'Yes']]],
            ['language' => 'en', 'replies' => self::GOOD, 'send' => true],
            ['language' => 'en', 'replies' => array_fill(0, 7, 'Yes')],
        ] as $answer) {
            try {
                $validator->validate($answer, 'en', ['Bob']);
                $this->fail('Accepted: '.json_encode($answer));
            } catch (AiOutputRejectedException $e) {
                $this->assertSame(AiOutputRejectedException::SCHEMA, $e->reason);
            }
        }
    }

    public function test_an_unusable_answer_is_not_paid_for_again_and_a_refusal_is_not_a_failure(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat] = $this->flaggedChat();

        // The model answers in another language than asked: nothing is shown or stored.
        $this->fakeReplies(self::GOOD, 'fr');
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk();
        Http::assertSentCount(1);
        $this->assertSame(0, SuggestedReply::query()->count());

        // After the cooldown the same prompt may be tried again.
        $this->travel(16)->minutes();
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');

        // Its own daily budget spent: nothing is sent, and that is remembered as nothing.
        $this->say($bob, $chat, 'Hello?');
        $this->travel(2)->minutes();
        config(['gocha.ai_pipeline.features.suggested_replies.daily_micros' => 0]);
        $sent = count(Http::recorded());
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->assertSame($sent, count(Http::recorded()));
        config(['gocha.ai_pipeline.features.suggested_replies.daily_micros' => 500_000]);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');
    }

    public function test_a_reader_whose_language_has_no_rules_gets_none(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat] = $this->flaggedChat();
        $alice->forceFill(['language' => 'ja'])->save();
        $this->fakeReplies(self::GOOD);

        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);

        Http::assertNothingSent();
        // Decided before any prompt was built: not an attempt that failed.
        $this->assertNothingRemembered($alice, $chat);
        $this->assertNotNull($bob);
    }

    // ------------------------------------------------- who may see them

    public function test_they_are_only_for_the_reader_and_only_while_the_chat_is_open_to_them(): void
    {
        $this->enableReplies();
        [$alice, $bob, $carol, $dave] = User::factory()->aiAlwaysOn()->count(4)->create()->all();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $asked = $this->say($bob, $group, 'Alice, who books the hotel?');
        $this->briefWith($alice, $group, $asked);
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertJsonCount(3, 'suggestions');

        // Another member gets their own (none: nothing is flagged for Carol), never Alice's.
        $this->actingAs($carol)->getJson("/api/conversations/{$group}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        // Someone outside the chat: the same 404 as a chat that does not exist.
        // A plain 404 (no "off" code: the app stops asking for this chat only).
        $this->actingAs($dave)->getJson("/api/conversations/{$group}/suggested-replies")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->actingAs($dave)->deleteJson("/api/conversations/{$group}/suggested-replies")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->actingAs($dave)->getJson('/api/conversations/999999/suggested-replies')->assertNotFound();

        // Alice leaves: her replies in the group go with her participant row, and a 404.
        ConversationParticipant::query()->where('conversation_id', $group)->where('user_id', $alice->id)->firstOrFail()->delete();
        $this->assertSame(0, SuggestedReply::query()->count());
        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_a_broadcast_recipient_gets_a_404(): void
    {
        $this->enableReplies();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $list = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'broadcast', 'name' => 'News', 'participantUserIds' => [$bob->id],
        ])->assertCreated()->json('conversation.id');
        $asked = Message::query()->create(['conversation_id' => $list, 'sender_user_id' => $alice->id, 'type' => 'text', 'body' => 'Who is coming?']);
        $this->briefWith($bob, $list, $asked);
        $this->storedRow($bob, $list, $asked);
        $this->fakeReplies(self::GOOD);

        $this->actingAs($bob)->getJson("/api/conversations/{$list}/suggested-replies")->assertNotFound();
        $this->actingAs($bob)->deleteJson("/api/conversations/{$list}/suggested-replies")->assertNotFound();
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function waysTheQuestionLeavesTheReadersView(): array
    {
        return [
            'the reader blocked the sender' => ['reader_blocks'],
            'the sender blocked the reader' => ['sender_blocks'],
            'deleted for everyone' => ['deleted'],
            'hidden by the reader' => ['hidden'],
        ];
    }

    /** @dataProvider waysTheQuestionLeavesTheReadersView */
    public function test_stored_replies_are_not_shown_once_the_question_left_the_readers_view(string $how): void
    {
        $this->enableReplies();
        [$alice, $bob, $carol] = User::factory()->aiAlwaysOn()->count(3)->create()->all();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $asked = $this->say($bob, $group, 'Alice, who books the hotel?');
        $this->briefWith($alice, $group, $asked);
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertJsonCount(3, 'suggestions');

        match ($how) {
            'reader_blocks' => UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $bob->id]),
            'sender_blocks' => UserBlock::query()->create(['blocker_user_id' => $bob->id, 'blocked_user_id' => $alice->id]),
            'deleted' => $this->actingAs($bob)->postJson("/api/conversations/{$group}/messages/{$asked->id}/delete", ['scope' => 'everyone'])->assertSuccessful(),
            'hidden' => $this->actingAs($alice)->postJson("/api/conversations/{$group}/messages/{$asked->id}/delete", ['scope' => 'me'])->assertSuccessful(),
        };
        if ($how === 'deleted') {
            // Gone with the message, before anyone reads again.
            $this->assertSame(0, SuggestedReply::query()->count());
        }

        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertOk()->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->assertSame(0, SuggestedReply::query()->count());
        Http::assertSentCount(1);
    }

    public function test_a_context_message_that_left_the_view_makes_the_row_stale(): void
    {
        $this->enableReplies();
        [$alice, $bob, $carol] = User::factory()->aiAlwaysOn()->count(3)->create()->all();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $context = $this->say($carol, $group, 'My flight lands at noon in Lisbon.');
        $asked = $this->say($bob, $group, 'Alice, who books the hotel?');
        $this->briefWith($alice, $group, $asked);
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertJsonCount(3, 'suggestions');
        Http::assertSent(fn (Request $request) => str_contains($this->userPrompt($request), 'Lisbon'));

        // Carol goes back to the shipped wording: her line may no longer be in a prompt, so
        // what was written with it is not shown. Past the window it is made again without it.
        $carol->forceFill(['ai_consent_version' => 1])->save();
        $this->assertNotNull($context);
        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->travel(2)->minutes();
        $this->actingAs($alice)->getJson("/api/conversations/{$group}/suggested-replies")->assertJsonCount(3, 'suggestions');
        Http::assertSentCount(2);
        $last = collect(Http::recorded())->last()[0];
        $this->assertStringNotContainsString('Lisbon', json_encode($last->data()));
    }

    public function test_reading_is_rate_limited(): void
    {
        $this->enableReplies();
        config(['gocha.suggested_replies.per_minute' => 2]);
        [$alice, $bob, $chat] = $this->flaggedChat();
        $this->fakeReplies(self::GOOD);

        foreach ([200, 200, 429] as $status) {
            $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertStatus($status);
        }
        $this->assertNotNull($bob);
    }

    // ------------------------------------------------- purges

    public function test_withdrawing_ai_consent_deletes_the_replies_of_both_sides(): void
    {
        $this->enableReplies();
        [$alice, $bob, $carol] = User::factory()->aiAlwaysOn()->count(3)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $other = $this->startAiConversation($bob, $carol);
        $toAlice = $this->say($bob, $chat, 'Alice, can you call the bank?');
        $toBob = $this->say($carol, $other, 'Bob, where are the keys?');
        $toCarol = $this->say($bob, $other, 'Carol, did you lock up?');
        // Alice's own; Bob's and Carol's in a chat Alice never wrote in.
        $this->storedRow($alice, $chat, $toAlice);
        $bobs = $this->storedRow($bob, $other, $toBob);
        $carols = $this->storedRow($carol, $other, $toCarol);

        // Bob withdraws: his own rows, and every reader's rows in the chats he wrote in.
        $this->actingAs($bob)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();
        Queue::assertPushed(PurgeAiDerivedData::class);
        (new PurgeAiDerivedData((int) $bob->id, now()->getTimestamp()))->handle();
        $this->assertSame(0, SuggestedReply::query()->count());

        // Alice withdraws: hers go; Bob's and Carol's chat, which she never wrote in, is untouched.
        $this->storedRow($alice, $chat, $toAlice);
        $carols = $this->storedRow($carol, $other, $toCarol);
        (new PurgeAiDerivedData((int) $alice->id, now()->getTimestamp()))->handle();
        $this->assertSame([$carols->id], SuggestedReply::query()->pluck('id')->all());

        // Only what was made up to the withdrawal: a row from after she turned AI back on stays.
        $later = $this->storedRow($alice, $chat, $toAlice);
        $later->forceFill(['generated_at' => now()->addHour()])->save();
        (new PurgeAiDerivedData((int) $alice->id, now()->getTimestamp()))->handle();
        $this->assertDatabaseHas('suggested_replies', ['id' => $later->id]);
        $this->assertNotNull($bobs);
    }

    public function test_deleting_an_account_deletes_its_replies_and_those_in_its_chats(): void
    {
        [$alice, $bob, $carol] = User::factory()->aiAlwaysOn()->count(3)->create()->all();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $other = $this->startAiConversation($bob, $carol);
        $this->say($alice, $group, 'I land at noon.');
        $toBob = $this->say($carol, $group, 'Bob, can you pick Alice up?');
        $fromCarol = $this->say($carol, $other, 'Bob, where are the keys?');
        // Bob's row in the group answers Carol's message, so no foreign key of it points at
        // Alice; but its prompt held her line. And Bob's row in a chat she was never in.
        $this->storedRow($bob, $group, $toBob);
        $kept = $this->storedRow($bob, $other, $fromCarol);
        // Alice left the group before deleting her account: her messages stay in it until then.
        ConversationParticipant::query()->where('conversation_id', $group)->where('user_id', $alice->id)->delete();

        $this->actingAs($alice)->postJson('/api/account/delete', ['confirm' => 'DELETE'])->assertOk();

        $this->assertSame([$kept->id], SuggestedReply::query()->pluck('id')->all());
    }

    public function test_deleting_a_message_for_everyone_deletes_the_replies_of_its_chat_only(): void
    {
        [$alice, $bob, $carol] = User::factory()->aiAlwaysOn()->count(3)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $other = $this->startAiConversation($bob, $carol);
        $context = $this->say($bob, $chat, 'I am at the bank now.');
        $asked = $this->say($bob, $chat, 'Alice, can you call them?');
        $fromCarol = $this->say($carol, $other, 'Bob, where are the keys?');
        $this->storedRow($alice, $chat, $asked);
        $kept = $this->storedRow($bob, $other, $fromCarol);

        // Not the question itself, a line the prompt held.
        $this->actingAs($bob)->postJson("/api/conversations/{$chat}/messages/{$context->id}/delete", ['scope' => 'everyone'])->assertSuccessful();

        $this->assertSame([$kept->id], SuggestedReply::query()->pluck('id')->all());
    }

    // ------------------------------------------------- the evaluation harness

    public function test_the_shipped_set_covers_english_and_two_more_languages_and_every_rule(): void
    {
        $set = SuggestedReplyEvaluator::load((string) config('gocha.suggested_replies.eval.fixture'));
        $languages = array_unique(array_column($set['cases'], 'language'));
        $this->assertContains('en', $languages);
        $this->assertGreaterThanOrEqual(3, count($languages));

        $result = app(SuggestedReplyEvaluator::class)->run($set);

        $this->assertSame([], $result['mismatches']);
        $this->assertSame($result['cases'], $result['passed']);
        foreach (['too_long', 'url', 'forbidden_characters', 'html', 'language', 'speaker', 'money', 'order', 'private_data', 'duplicate', 'extra'] as $rule) {
            $this->assertGreaterThan(0, $result['dropped'][$rule] ?? 0, $rule.' is never seen to drop an option');
        }
        $this->assertGreaterThan(0, $result['rejected']);
        $this->assertSame($result['offered'], $result['kept'] + array_sum($result['dropped']) + 1);
    }

    public function test_the_harness_reports_a_case_that_does_not_come_out_as_expected(): void
    {
        $case = fn (array $replies, array $expected) => [
            'id' => 'c', 'language' => 'en', 'question' => 1,
            'messages' => [['id' => 1, 'from' => 'Bob', 'text' => 'Dinner?']],
            'recorded' => ['language' => 'en', 'replies' => $replies], 'expected' => $expected,
        ];
        $run = fn (array $case) => app(SuggestedReplyEvaluator::class)->run(['cases' => [$case]]);

        $this->assertSame([], $run($case(['Yes.', 'I will pay.'], ['kept' => 1, 'dropped' => ['money' => 1]]))['mismatches']);
        $this->assertSame('kept 1, expected 2', $run($case(['Yes.', 'I will pay.'], ['kept' => 2]))['mismatches'][0]['error']);
        $this->assertStringStartsWith('dropped', $run($case(['Yes.', 'I will pay.'], ['kept' => 1, 'dropped' => ['order' => 1]]))['mismatches'][0]['error']);
        $this->assertSame('answer not refused', $run($case(['Yes.'], ['kept' => 0, 'rejected' => true]))['mismatches'][0]['error']);
    }

    public function test_the_command_only_reaches_the_model_with_the_live_flag_and_refuses_it_where_it_must(): void
    {
        Http::fake(['*' => Http::response($this->openAiAnswer(['language' => 'en', 'replies' => ['Yes.']]), 200)]);

        $this->artisan('gocha:ai-eval', ['suite' => 'suggested-replies', '--enforce' => true])
            ->expectsOutputToContain('mode=offline')
            ->assertSuccessful();
        Http::assertNothingSent();

        // Outside resources/ai-eval/ and in production --live is refused before anything is read.
        $outside = tempnam(sys_get_temp_dir(), 'eval').'.json';
        copy((string) config('gocha.suggested_replies.eval.fixture'), $outside);
        try {
            $this->artisan('gocha:ai-eval', ['suite' => 'suggested-replies', '--live' => true, '--fixture' => $outside])
                ->expectsOutputToContain('--live only runs a set under resources/ai-eval/')
                ->assertFailed();
        } finally {
            @unlink($outside);
        }
        $this->app['env'] = 'production';
        try {
            $this->artisan('gocha:ai-eval', ['suite' => 'suggested-replies', '--live' => true])
                ->expectsOutputToContain('--live is refused in production')
                ->assertFailed();
        } finally {
            $this->app['env'] = 'testing';
        }
        Http::assertNothingSent();

        // Only --live calls the client (faked here): once per case, with the replies prompt.
        $cases = count(SuggestedReplyEvaluator::load((string) config('gocha.suggested_replies.eval.fixture'))['cases']);
        $this->artisan('gocha:ai-eval', ['suite' => 'suggested-replies', '--live' => true])
            ->expectsOutputToContain('mode=live')
            ->assertSuccessful();
        Http::assertSentCount($cases);
        Http::assertSent(fn (Request $request) => str_contains($this->userPrompt($request), 'Reply language: he'));
    }

    // ------------------------------------------------- PR #125 review fixes

    /**
     * @return array<string, array{0: string}>
     */
    public static function waysTheRowIsDeletedAndComesBack(): array
    {
        return [
            'profile language flipped away and back' => ['language'],
            'sender blocked and unblocked' => ['block'],
            'a message deleted for everyone' => ['delete'],
        ];
    }

    /** @dataProvider waysTheRowIsDeletedAndComesBack */
    public function test_a_deleted_row_does_not_allow_a_second_paid_call_within_the_window(string $how): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat, $asked] = $this->flaggedChat();
        $context = $this->say($bob, $chat, 'It is about the rent.');
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');

        // Something deletes the row (a read with no context, or the deletion itself), then
        // it is undone, all inside the minute.
        if ($how === 'language') {
            $alice->forceFill(['language' => 'ja'])->save();
            $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
            $alice->forceFill(['language' => 'en'])->save();
        } elseif ($how === 'block') {
            $block = UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $bob->id]);
            $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
            $block->delete();
        } else {
            $this->actingAs($bob)->postJson("/api/conversations/{$chat}/messages/{$context->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        }
        $this->assertSame(0, SuggestedReply::query()->count());

        $this->travel(30)->seconds();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        Http::assertSentCount(1);

        // Past the window: made again.
        $this->travel(31)->seconds();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")
            ->assertJsonCount(3, 'suggestions')->assertJsonPath('messageId', (string) $asked->id);
        Http::assertSentCount(2);
    }

    public function test_a_dismissal_survives_the_row_being_deleted(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat, $asked] = $this->flaggedChat();
        $context = $this->say($bob, $chat, 'It is about the rent.');
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');
        $this->actingAs($alice)->deleteJson("/api/conversations/{$chat}/suggested-replies")->assertOk();

        // Another message of the chat is deleted for everyone, which deletes the chat's rows:
        // the marker is not on the row, so it stays (it holds no text).
        $this->actingAs($bob)->postJson("/api/conversations/{$chat}/messages/{$context->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        $this->travel(2)->hours();

        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertExactJson(['suggestions' => [], 'messageId' => null]);
        Http::assertSentCount(1);
        $this->assertSame(0, SuggestedReply::query()->count());

        // It is per question: hiding is not for the chat.
        $this->assertTrue(Cache::has('suggested-replies:dismissed:'.$alice->id.':'.$chat.':'.$asked->id));
    }

    public function test_one_person_has_at_most_two_generations_in_flight(): void
    {
        $this->enableReplies();
        [$alice, $bob, $chat] = $this->flaggedChat();
        $this->fakeReplies(self::GOOD);
        // Two calls of Alice's are running (other chats).
        $first = Cache::lock('suggested-replies:inflight:'.$alice->id.':0', 45);
        $second = Cache::lock('suggested-replies:inflight:'.$alice->id.':1', 45);
        $this->assertTrue($first->get() && $second->get());

        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertExactJson(['suggestions' => [], 'messageId' => null]);
        Http::assertNothingSent();

        // Someone else is not held up by Alice's calls.
        [$carol, , $other] = $this->flaggedChat();
        $this->actingAs($carol)->getJson("/api/conversations/{$other}/suggested-replies")->assertJsonCount(3, 'suggestions');
        Http::assertSentCount(1);

        // One finishes: the next ask (no window started, nothing was sent) is made at once.
        $second->release();
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');
        Http::assertSentCount(2);
        // And its slot was given back.
        $this->assertTrue(Cache::lock('suggested-replies:inflight:'.$alice->id.':1', 45)->get());
        $first->release();
        $this->assertNotNull($bob);
    }

    public function test_a_store_that_loses_a_race_answers_nothing_instead_of_failing(): void
    {
        $this->enableReplies();
        [$alice, , $chat] = $this->flaggedChat();
        $this->fakeReplies(self::GOOD);
        // The insert fails, as for a deadlock victim or a lock wait timeout. (Not worded
        // as one: Laravel would then leave the test's own outer transaction to the
        // server, which does not roll back a simulated failure.)
        DB::listen(function ($query) {
            if (str_starts_with(str_replace('`', '"', $query->sql), 'insert into "suggested_replies"')) {
                throw new \RuntimeException('Simulated failure of the store transaction.');
            }
        });

        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertOk()->assertExactJson(['suggestions' => [], 'messageId' => null]);
        $this->assertSame(0, SuggestedReply::query()->count());
    }

    public function test_delete_for_everyone_locks_the_conversation_before_the_message(): void
    {
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $message = $this->say($bob, $chat, 'Wrong chat, sorry.');

        $statements = $this->statementsDuring(function () use ($bob, $chat, $message) {
            $this->actingAs($bob)->postJson("/api/conversations/{$chat}/messages/{$message->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        });
        $inTransaction = $this->transactionOf($statements, 'update "messages" set "deleted_at"');

        // orders.md section 5: the conversation row, then the message (SuggestedReplyService::store's order).
        $conversation = $this->firstIndex($inTransaction, '/^select .* from "conversations" where "conversations"."id" = \?/');
        $messageLock = $this->firstIndex($inTransaction, '/^select .* from "messages" where "messages"."id" = \?/');
        $this->assertNotNull($conversation, implode("\n", $inTransaction));
        $this->assertNotNull($messageLock, implode("\n", $inTransaction));
        $this->assertLessThan($messageLock, $conversation);
        $this->assertNotNull(Message::query()->findOrFail($message->id)->deleted_at);
    }

    public function test_a_group_post_action_locks_the_users_row_before_the_message(): void
    {
        [$alice, $bob, $carol] = User::factory()->count(3)->create()->all();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Picnic', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $poll = $this->actingAs($alice)->postJson("/api/conversations/{$group}/messages", [
            'type' => 'poll', 'question' => 'Picnic day?', 'kind' => 'vote', 'options' => ['Saturday', 'Sunday'],
        ])->assertCreated()->json('message.id');

        $statements = $this->statementsDuring(function () use ($bob, $group, $poll) {
            $this->actingAs($bob)->postJson("/api/conversations/{$group}/messages/{$poll}/act", ['action' => 'vote', 'choice' => 'o1'])->assertOk();
        });
        $inTransaction = $this->transactionOf($statements, 'insert into "message_responses"');

        $users = $this->firstIndex($inTransaction, '/ from "users" where "users"."id" = \?/');
        $messageLock = $this->firstIndex($inTransaction, '/^select .* from "messages" where "messages"."id" = \?/');
        $this->assertNotNull($users, implode("\n", $inTransaction));
        $this->assertLessThan($messageLock, $users);
    }

    public function test_removing_someone_from_a_chat_deletes_their_replies_there(): void
    {
        [$alice, $bob, $carol] = User::factory()->aiAlwaysOn()->count(3)->create()->all();
        $list = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'broadcast', 'name' => 'News', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $asked = Message::query()->create(['conversation_id' => $list, 'sender_user_id' => $alice->id, 'type' => 'text', 'body' => 'Who is coming?']);
        $other = $this->startAiConversation($bob, $carol);
        $elsewhere = $this->say($carol, $other, 'Bob, where are the keys?');
        $this->storedRow($bob, $list, $asked);
        $kept = [$this->storedRow($carol, $list, $asked)->id, $this->storedRow($bob, $other, $elsewhere)->id];

        $this->actingAs($alice)->deleteJson("/api/conversations/{$list}/participants/{$bob->id}")->assertOk();

        // Bob's row in that list only.
        $this->assertSame($kept, SuggestedReply::query()->orderBy('id')->pluck('id')->all());
    }

    public function test_the_chat_list_says_which_chats_to_ask_for_only_while_it_is_on(): void
    {
        [$alice, $bob, $chat, $asked] = $this->flaggedChat();
        $quiet = $this->startAiConversation($alice, User::factory()->aiAlwaysOn()->create());
        $flags = function () use ($alice) {
            $rows = collect($this->actingAs($alice)->getJson('/api/conversations')->assertOk()->json('conversations'))->keyBy('id');

            return $rows->map(fn (array $row) => array_key_exists('suggestedReplies', $row) ? $row['suggestedReplies'] : 'absent')->all();
        };

        // Off: the rows are as they were, no new field.
        $this->assertSame([$chat => 'absent', $quiet => 'absent'], $flags());
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}")->assertOk()->assertJsonMissingPath('conversation.suggestedReplies');

        $this->enableReplies();
        $this->assertSame([$chat => true, $quiet => false], $flags());
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}")->assertJsonPath('conversation.suggestedReplies', true);
        $this->actingAs($alice)->getJson("/api/conversations/{$quiet}")->assertJsonPath('conversation.suggestedReplies', false);
        // Bob has no open question there.
        $this->actingAs($bob)->getJson("/api/conversations/{$chat}")->assertJsonPath('conversation.suggestedReplies', false);

        // Hidden by the reader: no longer worth asking.
        $this->fakeReplies(self::GOOD);
        $this->actingAs($alice)->getJson("/api/conversations/{$chat}/suggested-replies")->assertJsonCount(3, 'suggestions');
        $this->actingAs($alice)->deleteJson("/api/conversations/{$chat}/suggested-replies")->assertOk();
        $this->assertSame([$chat => false, $quiet => false], $flags());
        Cache::forget('suggested-replies:dismissed:'.$alice->id.':'.$chat.':'.$asked->id);
        $this->assertSame([$chat => true, $quiet => false], $flags());

        // The sender no longer allows the feature (attention lowered to version 1, so the
        // question is still flagged in Catch Up), or the reader's language has no rules.
        config(['gocha.ai.consent.feature_versions.attention' => 1]);
        $bob->forceFill(['ai_consent_version' => 1])->save();
        $this->assertSame([$chat => false, $quiet => false], $flags());
        $bob->forceFill(['ai_consent_version' => 2])->save();
        $alice->forceFill(['language' => 'ja'])->save();
        $this->assertSame([$chat => false, $quiet => false], $flags());
        $alice->forceFill(['language' => 'en'])->save();

        // Answered: resolved.
        $this->say($alice, $chat, 'Done.');
        $this->assertSame([$chat => false, $quiet => false], $flags());
        // Reading the list never calls the model.
        Http::assertSentCount(1);
    }

    // ------------------------------------------------- helpers

    private function enableReplies(): void
    {
        $this->enableAiPipeline();
        config(['gocha.attention.enabled' => true, 'gocha.suggested_replies.enabled' => true]);
    }

    /**
     * Alice and Bob in a private chat where Bob asked something and Alice's
     * Catch Up brief names it as an open question.
     *
     * @return array{0: User, 1: User, 2: int, 3: Message}
     */
    private function flaggedChat(): array
    {
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you call the bank today?');
        $this->briefWith($alice, $chat, $asked);

        return [$alice, $bob, $chat, $asked];
    }

    /** No failed attempt is remembered for this reader and chat (the service's failure memory). */
    private function assertNothingRemembered(User $reader, int $conversationId): void
    {
        $this->assertNull(Cache::get('ai:suggested_replies:failed:'.$reader->id.':'.$conversationId));
    }

    /** A brief of this chat for this reader with an open question on $message. */
    private function briefWith(User $reader, int $conversationId, Message $message): CatchUpBrief
    {
        return CatchUpBrief::query()->create([
            'user_id' => $reader->id, 'conversation_id' => $conversationId, 'summary' => 'A recap.', 'attention' => [], 'plans' => [],
            'priority' => 'medium', 'source_message_id' => $message->id, 'generated_at' => now(),
            'items' => [['kind' => 'needs_attention', 'reason' => 'About message '.$message->id, 'messageId' => $message->id, 'signal' => 'question']],
        ]);
    }

    private function storedRow(User $reader, int $conversationId, Message $message): SuggestedReply
    {
        return SuggestedReply::query()->create([
            'user_id' => $reader->id, 'conversation_id' => $conversationId, 'message_id' => $message->id,
            'source_hash' => str_repeat('0', 64), 'language' => 'en', 'options' => self::GOOD, 'generated_at' => now(),
        ]);
    }

    /** @param  list<string>  $replies */
    private function fakeReplies(array $replies, string $language = 'en'): void
    {
        $this->fakeAnswer(['language' => $language, 'replies' => $replies]);
    }

    /**
     * One stub for the whole test (the first Http::fake stub wins, so a second
     * call would not replace it); it answers with whatever was set last.
     *
     * @param  array<string, mixed>|\Closure(): array<string, mixed>  $answer
     */
    private function fakeAnswer(array|\Closure $answer): void
    {
        if ($this->answer === null) {
            Http::fake(['https://api.openai.com/v1/chat/completions' => fn () => Http::response(
                $this->openAiAnswer($this->answer instanceof \Closure ? ($this->answer)() : $this->answer),
                200,
            )]);
        }
        $this->answer = $answer;
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function openAiAnswer(array $content): array
    {
        return [
            'choices' => [['message' => ['content' => json_encode($content)]]],
            'usage' => ['prompt_tokens' => 800, 'completion_tokens' => 60],
        ];
    }

    private function userPrompt(Request $request): string
    {
        return (string) data_get($request->data(), 'messages.1.content');
    }

    /**
     * Every SQL statement run during $run (identifiers in double quotes), with
     * "BEGIN" where a transaction (or savepoint) began.
     *
     * @return list<string>
     */
    private function statementsDuring(\Closure $run): array
    {
        $statements = [];
        $recording = true;
        DB::listen(function ($query) use (&$statements, &$recording) {
            if ($recording) {
                // One quoting for SQLite and MySQL.
                $statements[] = str_replace('`', '"', $query->sql);
            }
        });
        Event::listen(TransactionBeginning::class, function () use (&$statements, &$recording) {
            if ($recording) {
                $statements[] = 'BEGIN';
            }
        });
        $run();
        $recording = false;

        return $statements;
    }

    /**
     * The statements of the transaction that ran $needle, from its BEGIN up to it.
     *
     * @param  list<string>  $statements
     * @return list<string>
     */
    private function transactionOf(array $statements, string $needle): array
    {
        foreach ($statements as $index => $sql) {
            if (str_starts_with($sql, $needle)) {
                $begin = $index;
                while ($begin > 0 && $statements[$begin] !== 'BEGIN') {
                    $begin--;
                }

                return array_slice($statements, $begin, $index - $begin + 1);
            }
        }
        $this->fail('Not run: '.$needle);
    }

    /** @param  list<string>  $statements */
    private function firstIndex(array $statements, string $pattern): ?int
    {
        foreach ($statements as $index => $sql) {
            if (preg_match($pattern, $sql) === 1) {
                return $index;
            }
        }

        return null;
    }

    private function say(User $from, int $conversationId, string $text): Message
    {
        $this->sendAiText($from, $conversationId, $text);

        return Message::query()->where('conversation_id', $conversationId)->latest('id')->firstOrFail();
    }
}
