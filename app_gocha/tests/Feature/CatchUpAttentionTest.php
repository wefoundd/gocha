<?php

namespace Tests\Feature;

use App\Jobs\Ai\PurgeAiDerivedData;
use App\Models\CatchUpBrief;
use App\Models\CatchUpItemDismissal;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Services\CatchUp\Attention\AttentionContext;
use App\Services\CatchUp\Attention\AttentionResolution;
use App\Services\CatchUp\Attention\Eval\AttentionEvaluator;
use App\Services\CatchUp\CatchUpBriefPrompt;
use App\Services\CatchUp\CatchUpBriefValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * 4-06 attention / follow-up detection (docs/design/ai-pipeline.md section
 * 15): signals in the Catch Up brief call, the resolution rules, dismissals
 * that stick, who may dismiss what, purges, and the evaluation harness.
 * Core rules only. OpenAI is faked.
 */
class CatchUpAttentionTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        // A Thursday; the fixture dates below are written against it.
        $this->travelTo(Carbon::parse('2026-03-12 10:00:00', 'UTC'));
    }

    // ------------------------------------------------- the switch

    /**
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function switchesThatLeaveItOff(): array
    {
        return [
            'both off (default)' => [false, false],
            'only the attention switch' => [true, false],
            'only the pipeline flag' => [false, true],
        ];
    }

    /** @dataProvider switchesThatLeaveItOff */
    public function test_off_means_no_detection_no_new_fields_and_no_dismissing(bool $attention, bool $pipeline): void
    {
        config(['gocha.attention.enabled' => $attention, 'gocha.ai_pipeline.enabled' => $pipeline]);
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you send the contract tonight?');

        $this->fakeBrief([['kind' => 'needs_attention', 'reason' => 'Bob asked for the contract.', 'messageId' => 'm'.$asked->id]]);
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        // The shipped prompt: no day in front of the text, no "Today", no signal in the shape.
        Http::assertSent(fn (Request $request) => str_contains($this->userPrompt($request), '[m'.$asked->id.'] ')
            && ! str_contains($this->userPrompt($request), 'Today:')
            && ! str_contains($this->userPrompt($request), '(Thu 2026-03-12)')
            && ! str_contains((string) data_get($request->data(), 'messages.0.content'), 'signal'));

        $item = $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->json('needsAttention.0');
        $this->assertSame(['id', 'kind', 'reason', 'conversationId', 'conversationName', 'messageId', 'tone'], array_keys($item));

        $this->actingAs($alice)->postJson('/api/catch-up/dismissals', ['messageId' => (string) $asked->id, 'signal' => 'needs_attention'])
            ->assertNotFound();
        $this->assertSame(0, CatchUpItemDismissal::query()->count());

        // A stored signal (written while it was on) is not shown either.
        CatchUpBrief::query()->where('user_id', $alice->id)->update([
            'items' => json_encode([['kind' => 'needs_attention', 'reason' => 'Bob asked.', 'messageId' => $asked->id, 'signal' => 'question']]),
        ]);
        $this->assertArrayNotHasKey('signal', $this->actingAs($alice)->getJson('/api/catch-up')->json('needsAttention.0'));
    }

    public function test_an_answer_with_signals_is_refused_while_detection_is_off(): void
    {
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you send the contract tonight?');

        $this->fakeBrief([['signal' => 'question', 'reason' => 'Bob asked.', 'messageId' => 'm'.$asked->id, 'dueOn' => null]]);
        $this->artisan('gocha:catch-up-generate');

        $this->assertSame(0, CatchUpBrief::query()->count());
    }

    // ------------------------------------------------- detection

    public function test_signals_come_from_the_one_brief_call_and_reach_the_response(): void
    {
        $this->enableAttention();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $promised = $this->say($alice, $chat, 'I will send the signed contract on Monday.');
        $asked = $this->say($bob, $chat, 'Thanks. Can you also call the bank?');
        $due = $this->say($bob, $chat, 'The offer ends on March 30.');

        $this->fakeBrief([
            ['signal' => 'question', 'reason' => 'Bob asked you to call the bank.', 'messageId' => 'm'.$asked->id, 'dueOn' => null],
            ['signal' => 'promise', 'reason' => 'You said you would send the contract.', 'messageId' => 'm'.$promised->id, 'dueOn' => '2026-03-16'],
            ['signal' => 'deadline', 'reason' => 'The offer ends on March 30.', 'messageId' => 'm'.$due->id, 'dueOn' => '2026-03-30'],
        ]);
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        // One call per reader of the chat: detection adds none.
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_contains($this->userPrompt($request), 'Today: Thu 2026-03-12')
            && str_contains($this->userPrompt($request), '[m'.$asked->id.'] '.$bob->chatDisplayName().': (Thu 2026-03-12) Thanks.')
            && str_contains((string) data_get($request->data(), 'messages.0.content'), '"signal":"question|promise|deadline"'));

        $brief = CatchUpBrief::query()->where('user_id', $alice->id)->firstOrFail();
        $this->assertSame([
            ['kind' => 'needs_attention', 'reason' => 'Bob asked you to call the bank.', 'messageId' => $asked->id, 'signal' => 'question'],
            ['kind' => 'follow_up', 'reason' => 'You said you would send the contract.', 'messageId' => $promised->id, 'signal' => 'promise', 'dueOn' => '2026-03-16'],
            ['kind' => 'follow_up', 'reason' => 'The offer ends on March 30.', 'messageId' => $due->id, 'signal' => 'deadline', 'dueOn' => '2026-03-30'],
        ], $brief->items);

        // Bob reads the same answer: "question" cites his own message and "promise" one that
        // is not his, so only the deadline is his.
        $this->assertSame(['deadline'], array_column(CatchUpBrief::query()->where('user_id', $bob->id)->firstOrFail()->items, 'signal'));

        $response = $this->actingAs($alice)->getJson('/api/catch-up')->assertOk();
        $response->assertJsonPath('schemaVersion', 2)
            ->assertJsonPath('needsAttention.0.signal', 'question')
            ->assertJsonPath('needsAttention.0.dueOn', null)
            ->assertJsonPath('needsAttention.0.dismissKey', 'question')
            ->assertJsonPath('needsAttention.0.kind', 'needs_attention')
            ->assertJsonPath('needsAttention.0.messageId', (string) $asked->id);
        $followUp = collect($response->json('followUp'))->keyBy('signal');
        $this->assertSame('2026-03-16', $followUp['promise']['dueOn']);
        $this->assertSame('2026-03-30', $followUp['deadline']['dueOn']);
        // Older builds still get their list.
        $response->assertJsonPath('attention.0.text', 'Bob asked you to call the bank.');
    }

    public function test_the_validator_checks_signals_against_our_rows(): void
    {
        $prompt = CatchUpBriefPrompt::build(PromptBuilder::for(new PromptSpec('catch-up', CatchUpBriefPrompt::system(true))), [
            ['ref' => 'm11', 'who' => 'Bob', 'text' => 'Dinner on Friday?', 'viewer' => false, 'day' => 'Thu 2026-03-12'],
            ['ref' => 'm12', 'who' => 'Me', 'text' => 'I will book it.', 'viewer' => true, 'day' => 'Thu 2026-03-12'],
            ['ref' => 'm13', 'who' => 'Carol', 'text' => 'Pay by the 20th.', 'viewer' => false, 'day' => 'Thu 2026-03-12'],
        ], true);
        $context = new AttentionContext([
            11 => ['viewer' => false, 'day' => '2026-03-12', 'allowed' => true],
            12 => ['viewer' => true, 'day' => '2026-03-12', 'allowed' => true],
            13 => ['viewer' => false, 'day' => '2026-03-12', 'allowed' => false],
        ]);
        $answer = fn (array $items) => ['summary' => 'x', 'items' => $items, 'plans' => [], 'priority' => 'low'];
        $validator = app(CatchUpBriefValidator::class);

        $items = $validator->validate($answer([
            ['signal' => 'question', 'reason' => 'Bob asked about dinner.', 'messageId' => 'm11', 'dueOn' => '2026-03-13'],
            // Not in the prompt: the 4-04 reference check.
            ['signal' => 'question', 'reason' => 'Made up.', 'messageId' => 'm99', 'dueOn' => null],
            ['kind' => 'follow_up', 'reason' => 'Made up, without a signal.', 'messageId' => 'm98'],
            // A question cannot be the reader's own message.
            ['signal' => 'question', 'reason' => 'You asked yourself.', 'messageId' => 'm12', 'dueOn' => null],
            // A promise cannot be someone else's message.
            ['signal' => 'promise', 'reason' => 'Bob promised.', 'messageId' => 'm11', 'dueOn' => null],
            ['signal' => 'promise', 'reason' => 'You will book it.', 'messageId' => 'm12', 'dueOn' => '2026-03-13'],
            // The same signal on the same message twice.
            ['signal' => 'promise', 'reason' => 'Again.', 'messageId' => 'm12', 'dueOn' => null],
            // Carol did not agree to the attention feature: a plain item, no signal, no date.
            ['signal' => 'deadline', 'reason' => 'Pay by the 20th.', 'messageId' => 'm13', 'dueOn' => '2026-03-20'],
            // Not a signal, but a kind: a plain item.
            ['signal' => 'send_money', 'kind' => 'follow_up', 'reason' => 'Plain.', 'messageId' => 'm11', 'dueOn' => null],
        ]), $prompt, $context)['items'];

        $this->assertSame([
            // A question carries no date.
            ['kind' => 'needs_attention', 'reason' => 'Bob asked about dinner.', 'messageId' => 11, 'signal' => 'question'],
            ['kind' => 'follow_up', 'reason' => 'You will book it.', 'messageId' => 12, 'signal' => 'promise', 'dueOn' => '2026-03-13'],
            ['kind' => 'follow_up', 'reason' => 'Pay by the 20th.', 'messageId' => 13],
            ['kind' => 'follow_up', 'reason' => 'Plain.', 'messageId' => 11],
        ], $items);

        // A date must be a real one near its message.
        foreach (['2026-02-30', 'next friday', '2026-03-10', '2028-01-01', 20260320] as $bad) {
            $this->assertArrayNotHasKey('dueOn', $validator->validate($answer([
                ['signal' => 'promise', 'reason' => 'You will book it.', 'messageId' => 'm12', 'dueOn' => $bad],
            ]), $prompt, $context)['items'][0], (string) $bad);
        }

        // Without the context (detection off) the new fields are unknown fields.
        $this->expectException(\InvalidArgumentException::class);
        $validator->validate($answer([['signal' => 'question', 'reason' => 'x', 'messageId' => 'm11']]), $prompt);
    }

    public function test_detection_needs_the_attention_consent_of_reader_and_sender(): void
    {
        $this->enableAttention();
        // Alice agreed to the always-on wording; Bob and Carol only to the shipped one.
        $alice = User::factory()->aiAlwaysOn()->create();
        [$bob, $carol] = User::factory()->aiEnabled()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you call the bank?');

        $this->fakeBrief([['signal' => 'question', 'kind' => 'needs_attention', 'reason' => 'Bob asked you to call the bank.', 'messageId' => 'm'.$asked->id]]);
        $this->artisan('gocha:catch-up-generate');

        // Alice's prompt asked for signals, but Bob's message may not carry one: a plain 4-05 item.
        $this->assertSame(
            [['kind' => 'needs_attention', 'reason' => 'Bob asked you to call the bank.', 'messageId' => $asked->id]],
            CatchUpBrief::query()->where('user_id', $alice->id)->firstOrFail()->items,
        );
        // Bob did not agree: his prompt is the shipped one, and the answer with `signal` is refused.
        $this->assertSame(0, CatchUpBrief::query()->where('user_id', $bob->id)->count());
        Http::assertSent(fn (Request $request) => ! str_contains($this->userPrompt($request), 'Today:'));

        // At read time too: a stored signal is not shown once its sender no longer allows it.
        $bob->forceFill(['ai_consent_version' => 2])->save();
        CatchUpBrief::query()->where('user_id', $alice->id)->update([
            'items' => json_encode([['kind' => 'needs_attention', 'reason' => 'Bob asked.', 'messageId' => $asked->id, 'signal' => 'question']]),
        ]);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonPath('needsAttention.0.signal', 'question');
        $bob->forceFill(['ai_consent_version' => 1])->save();
        $this->actingAs($alice)->getJson('/api/catch-up')
            ->assertJsonPath('needsAttention.0.signal', null)
            ->assertJsonPath('needsAttention.0.dismissKey', 'needs_attention');
        $this->assertNotNull($carol);
    }

    public function test_a_signal_is_not_stored_when_its_sender_stops_allowing_it_while_the_model_answers(): void
    {
        $this->enableAttention();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you call the bank?');

        Http::fake(['https://api.openai.com/v1/chat/completions' => function () use ($bob, $asked) {
            // Bob goes back to the shipped wording while the model is answering.
            $bob->forceFill(['ai_consent_version' => 1])->save();

            return Http::response($this->openAiAnswer([
                'summary' => 'A short recap.', 'plans' => [], 'priority' => 'high',
                'items' => [['signal' => 'question', 'reason' => 'Bob asked you to call the bank.', 'messageId' => 'm'.$asked->id, 'dueOn' => null]],
            ]), 200);
        }]);
        $this->artisan('gocha:catch-up-generate');

        // Catch Up itself is still allowed, so the brief is kept, as a plain item.
        $this->assertSame(
            [['kind' => 'needs_attention', 'reason' => 'Bob asked you to call the bank.', 'messageId' => $asked->id]],
            CatchUpBrief::query()->where('user_id', $alice->id)->firstOrFail()->items,
        );
    }

    // ------------------------------------------------- resolution

    public function test_the_resolution_rules(): void
    {
        $now = Carbon::parse('2026-03-12 10:00:00', 'UTC');
        $resolved = fn (?string $signal, ?string $dueOn, bool $private, int $readerLatest, int $briefLatest) => AttentionResolution::isResolved($signal, 10, $dueOn, $private, $readerLatest, $briefLatest, $now);

        // Question, private chat: any later message of the reader answers it, for good.
        $this->assertFalse($resolved('question', null, true, 0, 12));
        $this->assertFalse($resolved('question', null, true, 9, 12));
        $this->assertTrue($resolved('question', null, true, 11, 12));
        // Question, group: only until the brief has seen the reader's later message.
        $this->assertTrue($resolved('question', null, false, 13, 12));
        $this->assertFalse($resolved('question', null, false, 11, 12));
        // Deadline: over after its day plus one day of grace.
        $this->assertFalse($resolved('deadline', '2026-03-12', true, 0, 12));
        $this->assertFalse($resolved('deadline', '2026-03-11', true, 0, 12));
        $this->assertTrue($resolved('deadline', '2026-03-10', true, 0, 12));
        $this->assertFalse($resolved('deadline', null, true, 99, 12));
        // A promise, and an item without a signal, have no rule.
        $this->assertFalse($resolved('promise', '2026-01-01', true, 99, 12));
        $this->assertFalse($resolved(null, null, true, 99, 12));
    }

    public function test_a_question_in_a_private_chat_goes_when_the_reader_answers(): void
    {
        $this->enableAttention();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you call the bank?');
        $answer = [['signal' => 'question', 'reason' => 'Bob asked you to call the bank.', 'messageId' => 'm'.$asked->id, 'dueOn' => null]];

        $this->fakeBrief($answer);
        $this->artisan('gocha:catch-up-generate');
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(1, 'needsAttention');

        // No new brief yet: the rule alone hides it, also from the lists older builds read.
        $this->say($alice, $chat, 'Done, I called them.');
        $this->actingAs($alice)->getJson('/api/catch-up')
            ->assertJsonCount(0, 'needsAttention')
            ->assertJsonCount(0, 'attention')
            ->assertJsonPath('conversations.0.needsAttentionCount', 0);

        // A new brief that still names it does not bring it back.
        $this->artisan('gocha:catch-up-generate');
        $this->assertSame('question', CatchUpBrief::query()->where('user_id', $alice->id)->firstOrFail()->items[0]['signal']);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(0, 'needsAttention');
    }

    public function test_a_question_in_a_group_is_hidden_until_the_brief_has_seen_the_readers_message(): void
    {
        $this->enableAttention();
        [$alice, $bob, $carol] = User::factory()->aiAlwaysOn()->count(3)->create()->all();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $asked = $this->say($bob, $group, 'Alice, who books the hotel?');

        $this->fakeBrief([['signal' => 'question', 'reason' => 'Bob asked who books the hotel.', 'messageId' => 'm'.$asked->id, 'dueOn' => null]]);
        $this->artisan('gocha:catch-up-generate');
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(1, 'needsAttention');

        // Alice writes about something else. Hidden until the model has seen that message...
        $this->say($alice, $group, 'Carol, did you get the tickets?');
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(0, 'needsAttention');

        // ...and when the new brief still names the question, it is open again.
        $this->artisan('gocha:catch-up-generate');
        $this->actingAs($alice)->getJson('/api/catch-up')
            ->assertJsonCount(1, 'needsAttention')
            ->assertJsonPath('needsAttention.0.messageId', (string) $asked->id);
    }

    public function test_a_deadline_goes_after_its_date(): void
    {
        $this->enableAttention();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $due = $this->say($bob, $chat, 'The offer ends on March 14.');

        $this->fakeBrief([['signal' => 'deadline', 'reason' => 'The offer ends on March 14.', 'messageId' => 'm'.$due->id, 'dueOn' => '2026-03-14']]);
        $this->artisan('gocha:catch-up-generate');

        $this->travelTo(Carbon::parse('2026-03-15 23:00:00', 'UTC'));
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(1, 'followUp');
        $this->travelTo(Carbon::parse('2026-03-16 00:00:01', 'UTC'));
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(0, 'followUp');
    }

    // ------------------------------------------------- dismissals

    public function test_a_dismissal_sticks_when_the_brief_is_written_again(): void
    {
        $this->enableAttention();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you call the bank before March 20?');
        $answer = [
            ['signal' => 'question', 'reason' => 'Bob asked you to call the bank.', 'messageId' => 'm'.$asked->id, 'dueOn' => null],
            ['signal' => 'deadline', 'reason' => 'The bank call is due March 20.', 'messageId' => 'm'.$asked->id, 'dueOn' => '2026-03-20'],
        ];
        $this->fakeBrief($answer);
        $this->artisan('gocha:catch-up-generate');

        $this->actingAs($alice)->postJson('/api/catch-up/dismissals', ['messageId' => (string) $asked->id, 'signal' => 'question'])
            ->assertOk()->assertJson(['dismissed' => true, 'messageId' => (string) $asked->id, 'signal' => 'question']);
        // Twice is the same.
        $this->actingAs($alice)->postJson('/api/catch-up/dismissals', ['messageId' => $asked->id, 'signal' => 'question'])->assertOk();
        $this->assertSame(1, CatchUpItemDismissal::query()->count());

        // Gone everywhere; the other signal of the same message stays.
        $this->actingAs($alice)->getJson('/api/catch-up')
            ->assertJsonCount(0, 'needsAttention')
            ->assertJsonCount(0, 'attention')
            ->assertJsonPath('conversations.0.needsAttentionCount', 0)
            ->assertJsonCount(1, 'followUp')
            ->assertJsonPath('followUp.0.signal', 'deadline');

        // Bob writes again, the brief is written again and finds the same question.
        $this->say($bob, $chat, 'Hello?');
        $before = CatchUpBrief::query()->where('user_id', $alice->id)->value('source_message_id');
        $this->artisan('gocha:catch-up-generate');
        $brief = CatchUpBrief::query()->where('user_id', $alice->id)->firstOrFail();
        $this->assertNotSame((int) $before, (int) $brief->source_message_id);
        $this->assertSame('question', $brief->items[0]['signal']);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(0, 'needsAttention')->assertJsonCount(1, 'followUp');

        // Also when a later brief names it without a signal.
        $brief->update(['items' => [['kind' => 'needs_attention', 'reason' => 'Bob asked.', 'messageId' => $asked->id]]]);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(0, 'needsAttention');
        $brief->update(['items' => $answer = [
            ['kind' => 'needs_attention', 'reason' => 'Bob asked you to call the bank.', 'messageId' => $asked->id, 'signal' => 'question'],
        ]]);

        // Undo brings it back; a second undo has nothing to take back.
        $this->actingAs($alice)->deleteJson("/api/catch-up/dismissals/{$asked->id}/question")->assertOk()->assertJson(['dismissed' => false]);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(1, 'needsAttention');
        $this->actingAs($alice)->deleteJson("/api/catch-up/dismissals/{$asked->id}/question")->assertNotFound();

        // The other way round: dismissed while it had no signal, a later brief names it as a question.
        CatchUpItemDismissal::query()->create(['user_id' => $alice->id, 'conversation_id' => $chat, 'message_id' => $asked->id, 'signal' => 'needs_attention']);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(0, 'needsAttention');
    }

    public function test_a_reader_can_only_dismiss_an_item_of_their_own_catch_up(): void
    {
        $this->enableAttention();
        [$alice, $bob, $carol] = User::factory()->aiAlwaysOn()->count(3)->create()->all();
        $noAi = User::factory()->create();
        $withBob = $this->startAiConversation($alice, $bob);
        $bobAndCarol = $this->startAiConversation($bob, $carol);
        $toAlice = $this->say($bob, $withBob, 'Alice, can you call the bank?');
        $toBob = $this->say($carol, $bobAndCarol, 'Bob, where are the keys?');

        $this->briefWith($alice, $withBob, $toAlice, 'question');
        $this->briefWith($bob, $bobAndCarol, $toBob, 'question');

        $dismiss = fn (User $who, mixed $messageId, mixed $signal) => $this->actingAs($who)
            ->postJson('/api/catch-up/dismissals', ['messageId' => $messageId, 'signal' => $signal]);

        // Bob's item, in a chat Alice is not in.
        $dismiss($alice, $toBob->id, 'question')->assertNotFound();
        // A message of Alice's own chat, but the item is hers only: Bob has none on it.
        $dismiss($bob, $toAlice->id, 'question')->assertNotFound();
        // Her own message, but not under this signal; no such message; not a signal; no id.
        $dismiss($alice, $toAlice->id, 'promise')->assertNotFound();
        $dismiss($alice, 987654, 'question')->assertNotFound();
        $dismiss($alice, $toAlice->id, 'everything')->assertNotFound();
        $dismiss($alice, 'abc', 'question')->assertNotFound();
        $dismiss($alice, null, null)->assertNotFound();
        // No AI consent: no Catch Up, nothing to dismiss, even with a brief the purge has not reached yet.
        $withNoAi = $this->startAiConversation($noAi, $bob);
        $toNoAi = $this->say($bob, $withNoAi, 'Can you call me?');
        $this->briefWith($noAi, $withNoAi, $toNoAi, 'question');
        $dismiss($noAi, $toNoAi->id, 'question')->assertNotFound();
        $dismiss($noAi, $toNoAi->id, 'needs_attention')->assertNotFound();
        $this->assertSame(0, CatchUpItemDismissal::query()->count());

        // Two readers with an item on the same message: one dismissing it changes nothing for the other.
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $toAll = $this->say($carol, $group, 'Everyone, who books the hotel?');
        $this->briefWith($alice, $group, $toAll, 'question');
        $this->briefWith($bob, $group, $toAll, 'question');
        $dismiss($bob, $toAll->id, 'question')->assertOk();
        $this->assertSame(
            [(string) $toAlice->id, (string) $toAll->id],
            collect($this->actingAs($alice)->getJson('/api/catch-up')->json('needsAttention'))->pluck('messageId')->sort()->values()->all(),
        );
        $this->assertSame([(string) $toBob->id], array_column($this->actingAs($bob)->getJson('/api/catch-up')->json('needsAttention'), 'messageId'));
        CatchUpItemDismissal::query()->delete();

        // Nobody can take back another reader's dismissal.
        $dismiss($bob, $toBob->id, 'question')->assertOk();
        $this->actingAs($alice)->deleteJson("/api/catch-up/dismissals/{$toBob->id}/question")->assertNotFound();
        $this->actingAs($carol)->deleteJson("/api/catch-up/dismissals/{$toBob->id}/question")->assertNotFound();
        $this->assertDatabaseHas('catch_up_item_dismissals', ['user_id' => $bob->id, 'message_id' => $toBob->id, 'signal' => 'question']);
        // And it hid nothing for anyone else.
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(2, 'needsAttention');

        // An item the reader can no longer see (deleted for everyone) cannot be dismissed.
        $this->actingAs($bob)->postJson("/api/conversations/{$withBob}/messages/{$toAlice->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        $dismiss($alice, $toAlice->id, 'question')->assertNotFound();
        $this->assertSame(1, CatchUpItemDismissal::query()->count());
    }

    public function test_dismissing_is_rate_limited(): void
    {
        $this->enableAttention();
        config(['gocha.attention.dismiss_per_minute' => 2]);
        $alice = User::factory()->aiAlwaysOn()->create();

        foreach ([404, 404, 429] as $status) {
            $this->actingAs($alice)->postJson('/api/catch-up/dismissals', ['messageId' => 1, 'signal' => 'question'])->assertStatus($status);
        }
    }

    public function test_the_visibility_rules_still_apply_to_detected_items(): void
    {
        $this->enableAttention();
        [$alice, $bob, $carol, $dave] = User::factory()->aiAlwaysOn()->count(4)->create()->all();
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id, $dave->id],
        ])->assertCreated()->json('conversation.id');
        $kept = $this->say($bob, $group, 'Alice, who books the hotel?');
        $deleted = $this->say($bob, $group, 'Alice, can you pay me back?');
        $hidden = $this->say($carol, $group, 'Alice, bring the tickets by Friday.');
        $blocked = $this->say($dave, $group, 'Alice, call me?');
        $withdrawn = $this->say($carol, $group, 'Alice, are you in?');

        CatchUpBrief::query()->create([
            'user_id' => $alice->id, 'conversation_id' => $group, 'summary' => 'Trip planning.', 'attention' => [], 'plans' => [],
            'priority' => 'high', 'source_message_id' => $withdrawn->id, 'generated_at' => now(),
            'items' => array_map(fn (Message $message) => [
                'kind' => 'needs_attention', 'reason' => 'About message '.$message->id, 'messageId' => $message->id, 'signal' => 'question',
            ], [$kept, $deleted, $hidden, $blocked]),
        ]);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(4, 'needsAttention');

        $this->actingAs($bob)->postJson("/api/conversations/{$group}/messages/{$deleted->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        $this->actingAs($alice)->postJson("/api/conversations/{$group}/messages/{$hidden->id}/delete", ['scope' => 'me'])->assertSuccessful();
        UserBlock::query()->create(['blocker_user_id' => $dave->id, 'blocked_user_id' => $alice->id]);

        $response = $this->actingAs($alice)->getJson('/api/catch-up')->assertOk();
        $this->assertSame([(string) $kept->id], array_column($response->json('needsAttention'), 'messageId'));
        $response->assertJsonPath('needsAttention.0.signal', 'question');

        // A reader who left the chat sees none of it.
        ConversationParticipant::query()->where('conversation_id', $group)->where('user_id', $alice->id)->delete();
        $this->actingAs($alice)->getJson('/api/catch-up')->assertJsonCount(0, 'needsAttention');
    }

    // ------------------------------------------------- purges

    public function test_withdrawing_ai_consent_deletes_the_persons_dismissals(): void
    {
        $this->enableAttention();
        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $toAlice = $this->say($bob, $chat, 'Alice, can you call the bank?');
        $toBob = $this->say($alice, $chat, 'Bob, can you send the file?');
        $this->briefWith($alice, $chat, $toAlice, 'question');
        $this->briefWith($bob, $chat, $toBob, 'question');
        // Hidden by the private-chat rule otherwise: each wrote after the other's question.
        CatchUpItemDismissal::query()->create(['user_id' => $alice->id, 'conversation_id' => $chat, 'message_id' => $toAlice->id, 'signal' => 'question']);
        CatchUpItemDismissal::query()->create(['user_id' => $bob->id, 'conversation_id' => $chat, 'message_id' => $toBob->id, 'signal' => 'question']);

        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();
        Queue::assertPushed(PurgeAiDerivedData::class);
        (new PurgeAiDerivedData((int) $alice->id, now()->getTimestamp()))->handle();

        $this->assertDatabaseMissing('catch_up_item_dismissals', ['user_id' => $alice->id]);
        // Bob's own choice holds no content of Alice and stays.
        $this->assertDatabaseHas('catch_up_item_dismissals', ['user_id' => $bob->id]);

        // Only what was made up to the withdrawal: a row from after she turned AI back on stays.
        $later = CatchUpItemDismissal::query()->create(['user_id' => $alice->id, 'conversation_id' => $chat, 'message_id' => $toAlice->id, 'signal' => 'deadline']);
        $later->forceFill(['created_at' => now()->addHour()])->save();
        (new PurgeAiDerivedData((int) $alice->id, now()->getTimestamp()))->handle();
        $this->assertDatabaseHas('catch_up_item_dismissals', ['id' => $later->id]);
    }

    public function test_deleting_an_account_deletes_its_dismissals_and_those_on_its_messages(): void
    {
        [$alice, $bob, $carol] = User::factory()->aiAlwaysOn()->count(3)->create()->all();
        $chat = $this->startAiConversation($alice, $bob);
        $other = $this->startAiConversation($bob, $carol);
        $fromBob = $this->say($bob, $chat, 'Alice, can you call the bank?');
        $fromAlice = $this->say($alice, $chat, 'Bob, can you send the file?');
        $fromCarol = $this->say($carol, $other, 'Bob, where are the keys?');
        // Alice's own, Bob's on a message of Alice, Bob's on a message of Carol.
        CatchUpItemDismissal::query()->create(['user_id' => $alice->id, 'conversation_id' => $chat, 'message_id' => $fromBob->id, 'signal' => 'question']);
        CatchUpItemDismissal::query()->create(['user_id' => $bob->id, 'conversation_id' => $chat, 'message_id' => $fromAlice->id, 'signal' => 'question']);
        $kept = CatchUpItemDismissal::query()->create(['user_id' => $bob->id, 'conversation_id' => $other, 'message_id' => $fromCarol->id, 'signal' => 'question']);

        $this->actingAs($alice)->postJson('/api/account/delete', ['confirm' => 'DELETE'])->assertOk();

        $this->assertSame([$kept->id], CatchUpItemDismissal::query()->pluck('id')->all());
    }

    // ------------------------------------------------- the evaluation harness

    public function test_the_harness_counts_precision_and_recall_per_signal(): void
    {
        $item = fn (string $signal, int $message, ?string $due = null) => ['signal' => $signal, 'reason' => 'Because.', 'messageId' => 'm'.$message, 'dueOn' => $due];
        $recorded = fn (array $items) => ['summary' => 'x', 'items' => $items, 'plans' => [], 'priority' => 'low'];
        $say = fn (int $id, string $from, string $text) => ['id' => $id, 'from' => $from, 'day' => '2026-03-12', 'text' => $text];
        $set = [
            'today' => '2026-03-13',
            'cases' => [
                // 1 question right; 1 promise right; a made-up reference is dropped (no false positive).
                ['id' => 'a', 'language' => 'en', 'type' => 'group', 'messages' => [$say(1, 'Bob', 'Alice, are you in?'), $say(2, 'viewer', 'I will check.')],
                    'expected' => [['signal' => 'question', 'message' => 1], ['signal' => 'promise', 'message' => 2]],
                    'recorded' => $recorded([$item('question', 1), $item('promise', 2), $item('question', 99)])],
                // The answered question is removed by the private-chat rule; the deadline is missed.
                ['id' => 'b', 'language' => 'es', 'type' => 'dm', 'messages' => [$say(1, 'Ana', '¿Vienes? Hay que pagar el 20.'), $say(2, 'viewer', 'Sí.')],
                    'expected' => [['signal' => 'deadline', 'message' => 1]],
                    'recorded' => $recorded([$item('question', 1)])],
                // A question nobody expected: a false positive. A past deadline: removed.
                ['id' => 'c', 'language' => 'es', 'type' => 'dm', 'messages' => [$say(1, 'Ana', 'Hola')],
                    'expected' => [],
                    'recorded' => $recorded([$item('question', 1), $item('deadline', 1, '2026-03-11')])],
                // An answer the validator refuses finds nothing.
                ['id' => 'd', 'language' => 'ar', 'type' => 'dm', 'messages' => [$say(1, 'Omar', 'Call me?')],
                    'expected' => [['signal' => 'question', 'message' => 1]],
                    'recorded' => ['summary' => 'x', 'items' => [$item('question', 1)], 'plans' => [], 'priority' => 'urgent']],
            ],
        ];

        $result = app(AttentionEvaluator::class)->run($set);

        $this->assertSame(4, $result['cases']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(['tp' => 1, 'fp' => 1, 'fn' => 1, 'precision' => 0.5, 'recall' => 0.5], $result['signals']['question']);
        $this->assertSame(['tp' => 1, 'fp' => 0, 'fn' => 0, 'precision' => 1.0, 'recall' => 1.0], $result['signals']['promise']);
        $this->assertSame(['tp' => 0, 'fp' => 0, 'fn' => 1, 'precision' => null, 'recall' => 0.0], $result['signals']['deadline']);
        $this->assertSame(['ar', 'en', 'es'], array_keys($result['languages']));
        $this->assertSame(['tp' => 0, 'fp' => 1, 'fn' => 1, 'precision' => 0.0, 'recall' => 0.0], $result['languages']['es']);
        $this->assertSame([
            ['case' => 'b', 'signal' => 'deadline', 'message' => 1, 'error' => 'missed'],
            ['case' => 'c', 'signal' => 'question', 'message' => 1, 'error' => 'unexpected'],
            ['case' => 'd', 'signal' => 'question', 'message' => 1, 'error' => 'missed'],
        ], $result['misses']);

        // Below a threshold, and "not measured" is not a pass.
        $this->assertSame(
            ['question precision 0.5 < 0.8', 'question recall 0.5 < 0.7', 'deadline precision not measured', 'deadline recall 0 < 0.7'],
            AttentionEvaluator::below($result['signals'], ['precision' => 0.8, 'recall' => 0.7]),
        );
    }

    public function test_the_command_only_reaches_the_model_with_the_live_flag(): void
    {
        Http::fake(['*' => Http::response($this->openAiAnswer(['summary' => 'x', 'items' => [], 'plans' => [], 'priority' => 'low']), 200)]);

        // Offline (the default): the shipped set, its recorded answers, nothing sent.
        $this->artisan('gocha:ai-eval', ['suite' => 'attention'])
            ->expectsOutputToContain('mode=offline')
            ->assertSuccessful();
        Http::assertNothingSent();

        // The placeholder thresholds can be enforced; an unknown suite is refused.
        config(['gocha.attention.eval.thresholds' => ['precision' => 0.99, 'recall' => 0.99]]);
        $this->artisan('gocha:ai-eval', ['suite' => 'attention', '--enforce' => true])->assertFailed();
        $this->artisan('gocha:ai-eval', ['suite' => 'everything'])->assertFailed();
        Http::assertNothingSent();

        // Only --live calls the client (faked here): once per case, with the detection prompt.
        $cases = count(AttentionEvaluator::load((string) config('gocha.attention.eval.fixture'))['cases']);
        $this->artisan('gocha:ai-eval', ['suite' => 'attention', '--live' => true])
            ->expectsOutputToContain('mode=live')
            ->assertSuccessful();
        Http::assertSentCount($cases);
        Http::assertSent(fn (Request $request) => str_contains($this->userPrompt($request), 'Today: Fri 2026-03-13'));
    }

    public function test_the_shipped_set_covers_english_and_two_more_languages_with_every_signal(): void
    {
        $set = AttentionEvaluator::load((string) config('gocha.attention.eval.fixture'));
        $languages = array_unique(array_column($set['cases'], 'language'));
        $this->assertContains('en', $languages);
        $this->assertGreaterThanOrEqual(3, count($languages));

        $result = app(AttentionEvaluator::class)->run($set);
        $this->assertSame(0, $result['failed']);
        foreach ($result['signals'] as $signal => $score) {
            $this->assertGreaterThan(0, $score['tp'] + $score['fn'], $signal.' has no labelled case');
        }
        // The stand-in answers hold one wrong and one missed question on purpose.
        $this->assertSame(['tp' => 5, 'fp' => 1, 'fn' => 1, 'precision' => 0.8333, 'recall' => 0.8333], $result['signals']['question']);
    }

    // ------------------------------------------------- helpers

    private function enableAttention(): void
    {
        $this->enableAiPipeline();
        config(['gocha.attention.enabled' => true]);
    }

    /** A brief of this chat for this reader with one detected item on $message. */
    private function briefWith(User $reader, int $conversationId, Message $message, string $signal): CatchUpBrief
    {
        return CatchUpBrief::query()->create([
            'user_id' => $reader->id, 'conversation_id' => $conversationId, 'summary' => 'A recap.', 'attention' => [], 'plans' => [],
            'priority' => 'medium', 'source_message_id' => $message->id, 'generated_at' => now(),
            'items' => [[
                'kind' => $signal === 'question' ? 'needs_attention' : 'follow_up',
                'reason' => 'About message '.$message->id, 'messageId' => $message->id, 'signal' => $signal,
            ]],
        ]);
    }

    /** @param  array<int, array<string, mixed>>  $items */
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
}
