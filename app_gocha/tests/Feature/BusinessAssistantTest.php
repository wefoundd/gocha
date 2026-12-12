<?php

namespace Tests\Feature;

use App\Jobs\Ai\AnswerBusinessCustomer;
use App\Jobs\Ai\PurgeAiDerivedData;
use App\Jobs\Push\SendCommercePushes;
use App\Models\BusinessListing;
use App\Models\CatchUpBrief;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Auth\AccountDeletionService;
use App\Services\Business\Assistant\BusinessAssistant;
use App\Services\Business\Assistant\BusinessAssistantCopy;
use App\Services\Business\Assistant\BusinessAssistantResponder;
use App\Services\Ai\Retrieval\RetrievalSources;
use App\Services\CatchUp\VisibleMessages;
use App\Services\Chat\ChatTypingService;
use App\Support\BusinessListingStatus;
use App\Support\MessageSenderKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommerceFixtures;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * 4-10 business assistant (docs/design/ai-pipeline.md section 19): off by
 * default; only a customer's text in a 1:1 business chat starts it; debounce;
 * silent while the owner is around; grounded answers or a hand-over once per
 * window with the owner told; suspended or unapproved businesses and
 * customers without consent get nothing; the automated mark and who it is
 * attributed to; automated messages never count as the owner's reply; soft
 * budgets; purges; never a model call inside the request. Core rules only.
 * OpenAI is faked.
 */
class BusinessAssistantTest extends TestCase
{
    use CommerceFixtures, InteractsWithAiPipeline, RefreshDatabase;

    /** What the faked model answers next. */
    private mixed $answer = null;

    /** Runs inside the faked call, before it answers (a race while the model is busy). */
    private ?\Closure $duringCall = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-12 10:00:00', 'UTC'));
    }

    // ------------------------------------------------------------ switches

    public function test_it_is_off_by_default_globally_and_per_business(): void
    {
        $this->assertFalse((bool) config('gocha.business_assistant.enabled'));
        $this->assertSame(2, (int) config('gocha.ai.consent.feature_versions.business_assistant'));
        $this->assertFalse(BusinessAssistant::enabled());

        $this->enableAiPipeline();
        config(['gocha.business_assistant.enabled' => true]);
        [$owner, $listing, $customer, $chat] = $this->shop(assistant: null);

        // A new listing starts with its switch off.
        $this->assertFalse((bool) $listing->fresh()->assistant_enabled);
        $this->actingAs($owner)->getJson('/api/businesses/mine')->assertOk()->assertJsonPath('listings.0.assistantEnabled', false);

        $this->say($customer, $chat, 'What time do you open?');
        Queue::assertNotPushed(AnswerBusinessCustomer::class);
        $this->assertSame('inactive', $this->respond($chat));
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function globalSwitchesThatLeaveItOff(): array
    {
        return [
            'both off' => [false, false],
            'only the assistant switch' => [true, false],
            'only the pipeline flag' => [false, true],
        ];
    }

    /** @dataProvider globalSwitchesThatLeaveItOff */
    public function test_any_global_switch_off_means_no_job_and_no_call(bool $assistant, bool $pipeline): void
    {
        config(['gocha.business_assistant.enabled' => $assistant, 'gocha.ai_pipeline.enabled' => $pipeline]);
        [, , $customer, $chat] = $this->shop();
        $this->fakeAnswer($this->good('We open at 08:00.'));

        $this->say($customer, $chat, 'What time do you open?');

        Queue::assertNotPushed(AnswerBusinessCustomer::class);
        $this->assertSame('disabled', $this->respond($chat));
        Http::assertNothingSent();
        $this->assertSame(0, $this->automated($chat)->count());
    }

    public function test_only_the_owner_can_switch_it_and_meta_says_whether_it_is_available(): void
    {
        [$owner, $listing, $customer] = $this->shop(assistant: null);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->postJson("/api/businesses/mine/{$listing->id}/assistant", ['enabled' => true])->assertForbidden();
        $this->actingAs($customer)->postJson("/api/businesses/mine/{$listing->id}/assistant", ['enabled' => true])->assertForbidden();
        $this->actingAs($owner)->postJson("/api/businesses/mine/{$listing->id}/assistant", [])->assertUnprocessable();
        $this->assertFalse((bool) $listing->fresh()->assistant_enabled);

        $this->actingAs($owner)->postJson("/api/businesses/mine/{$listing->id}/assistant", ['enabled' => true])
            ->assertOk()->assertJsonPath('listing.assistantEnabled', true);
        $this->assertTrue((bool) $listing->fresh()->assistant_enabled);
        // Not in the public payload.
        $this->getJson("/api/businesses/{$listing->slug}")->assertOk()->assertJsonMissingPath('listing.assistantEnabled');

        $this->getJson('/api/meta')->assertOk()->assertJsonPath('businessAi.assistant', false);
        $this->enable();
        $this->getJson('/api/meta')->assertOk()->assertJsonPath('businessAi.assistant', true);

        $this->actingAs($owner)->postJson("/api/businesses/mine/{$listing->id}/assistant", ['enabled' => false])
            ->assertOk()->assertJsonPath('listing.assistantEnabled', false);
    }

    // ------------------------------------------------------------- trigger

    public function test_a_customer_text_in_a_business_chat_queues_one_delayed_job_on_the_ai_queue(): void
    {
        $this->enable();
        [, , $customer, $chat] = $this->shop();

        $this->say($customer, $chat, 'Hi!');
        $this->say($customer, $chat, 'What time do you open on Saturday?');
        $this->say($customer, $chat, 'And do you have oat milk?');

        // Debounce: one job for the burst, delayed by the window, on the `ai` queue.
        Queue::assertPushed(AnswerBusinessCustomer::class, 1);
        Queue::assertPushed(AnswerBusinessCustomer::class, fn (AnswerBusinessCustomer $job) => $job->conversationId === $chat
            && $job->delay === 20 && $job->queue === 'ai');
        // Nothing was asked inside those requests.
        Http::assertNothingSent();

        // Once the job ran, the next message opens a new window.
        $this->fakeAnswer($this->good('On Saturdays we are open from 08:00 to 14:00.', 'hours'));
        (new AnswerBusinessCustomer($chat))->handle(app(BusinessAssistantResponder::class));
        $this->travel(2)->minutes();
        $this->say($customer, $chat, 'Thanks!');
        Queue::assertPushed(AnswerBusinessCustomer::class, 2);
    }

    public function test_the_owner_side_personal_chats_groups_broadcasts_and_non_text_never_trigger_it(): void
    {
        $this->enable();
        [$owner, , $customer, $chat] = $this->shop();

        // The owner's own messages.
        $this->say($owner, $chat, 'Hello, how can I help?');
        // A personal chat between the same two people.
        $personal = $this->startAiConversation($customer, $owner);
        $this->say($customer, $personal, 'Hey, personal question');
        // A group with the owner in it.
        $group = (int) $this->actingAs($customer)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Friends', 'participantUserIds' => [$owner->id],
        ])->assertCreated()->json('conversation.id');
        $this->say($customer, $group, 'Group hello');
        // A broadcast list that includes the owner.
        $broadcast = (int) $this->actingAs($customer)->postJson('/api/conversations', [
            'type' => 'broadcast', 'name' => 'News', 'participantUserIds' => [$owner->id],
        ])->assertCreated()->json('conversation.id');
        $this->say($customer, $broadcast, 'Broadcast hello');
        // An emoji from the customer in the business chat.
        $this->actingAs($customer)->postJson("/api/conversations/{$chat}/messages", ['type' => 'emoji', 'text' => '👍'])->assertCreated();

        Queue::assertNotPushed(AnswerBusinessCustomer::class);

        // The responder refuses the same chats if a job ever reached it.
        $this->assertSame('not_business', $this->respond($personal));
        $this->assertSame('not_business', $this->respond($group));
        $this->assertSame('not_business', $this->respond($broadcast));
        // Newest message is the customer's emoji: nothing to answer.
        $this->assertSame('not_waiting', $this->respond($chat));
        Http::assertNothingSent();
    }

    public function test_the_hook_ignores_automated_rows_other_senders_and_non_dm_rows_even_when_handed_them(): void
    {
        $this->enable();
        [$owner, , $customer, $chat] = $this->shop();
        $hook = app(BusinessAssistant::class);
        $stranger = User::factory()->aiAlwaysOn()->create();
        $row = fn (array $attributes) => Message::query()->create($attributes + [
            'conversation_id' => $chat, 'sender_user_id' => $customer->id, 'type' => 'text', 'body' => 'Hello?',
        ]);

        // An automated row (as if it ever passed through the send hook) never starts another answer.
        $hook->messagesCreated([$row(['sender_user_id' => $owner->id, 'sender_kind' => MessageSenderKind::BUSINESS_ASSISTANT])]);
        $hook->messagesCreated([$row(['sender_kind' => MessageSenderKind::BUSINESS_ASSISTANT])]);
        // Only the chat's customer: nobody else in the chat starts it.
        $hook->messagesCreated([$row(['sender_user_id' => $stranger->id])]);
        Queue::assertNotPushed(AnswerBusinessCustomer::class);

        // A business chat that is not a 1:1 chat never starts it.
        \App\Models\Conversation::query()->whereKey($chat)->update(['type' => 'group']);
        $hook->messagesCreated([$row([])]);
        Queue::assertNotPushed(AnswerBusinessCustomer::class);

        // The same customer row in the 1:1 chat does.
        \App\Models\Conversation::query()->whereKey($chat)->update(['type' => 'dm']);
        $hook->messagesCreated([$row([])]);
        Queue::assertPushed(AnswerBusinessCustomer::class, 1);
    }

    public function test_a_job_on_a_sync_queue_outside_tests_is_never_queued_so_no_model_call_runs_in_the_request(): void
    {
        $this->enable();
        [, , $customer, $chat] = $this->shop();
        $this->fakeAnswer($this->good('We open at 08:00.'));
        // As production today: a `sync` queue outside local and testing.
        $this->app['env'] = 'production';
        config(['queue.default' => 'sync']);

        $this->say($customer, $chat, 'What time do you open?');

        Queue::assertNotPushed(AnswerBusinessCustomer::class);
        Http::assertNothingSent();
        $this->assertSame(0, $this->automated($chat)->count());
        $this->getJson('/api/meta')->assertOk()->assertJsonPath('businessAi.assistant', false);
    }

    // --------------------------------------------------- owner is around

    public function test_an_owner_reply_in_the_last_minutes_keeps_it_silent(): void
    {
        $this->enable();
        [$owner, , $customer, $chat] = $this->shop();
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));

        $this->say($owner, $chat, 'Hi there!');
        $this->travel(5)->minutes();
        $this->say($customer, $chat, 'What time do you open?');
        $this->assertSame('owner_active', $this->respond($chat));
        Http::assertNothingSent();

        // Past the quiet window the assistant answers.
        $this->travel(6)->minutes();
        $this->say($customer, $chat, 'Hello?');
        $this->assertSame('answered', $this->respond($chat));
    }

    public function test_an_owner_who_is_typing_or_has_read_the_message_keeps_it_silent(): void
    {
        $this->enable();
        [$owner, , $customer, $chat] = $this->shop();
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));
        $this->say($customer, $chat, 'What time do you open?');

        app(ChatTypingService::class)->setTyping(\App\Models\Conversation::query()->findOrFail($chat), $owner, true);
        $this->assertSame('owner_active', $this->respond($chat));
        app(ChatTypingService::class)->setTyping(\App\Models\Conversation::query()->findOrFail($chat), $owner, false);

        $this->travel(1)->minutes();
        $this->actingAs($owner)->postJson("/api/conversations/{$chat}/read")->assertOk();
        $this->assertSame('owner_active', $this->respond($chat));
        Http::assertNothingSent();

        // A newer customer message the owner has not read: it answers.
        $this->travel(1)->minutes();
        $this->say($customer, $chat, 'Anyone?');
        $this->assertSame('answered', $this->respond($chat));
    }

    public function test_an_owner_reply_while_the_model_is_busy_wins(): void
    {
        $this->enable();
        [$owner, , $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'What time do you open?');
        $this->duringCall = fn () => Message::query()->create([
            'conversation_id' => $chat, 'sender_user_id' => $owner->id, 'type' => 'text', 'body' => 'We open at 8.',
        ]);
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));

        $this->assertSame('owner_active', $this->respond($chat));
        $this->assertSame(0, $this->automated($chat)->count());
    }

    // ------------------------------------------------------ the message

    public function test_an_answer_is_marked_automated_attributed_to_the_business_and_pushed_like_a_business_message(): void
    {
        $this->enable();
        [$owner, $listing, $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'How much is a latte?');
        $ownerUnread = $this->unread($owner, $chat);
        $this->fakeAnswer($this->good('A latte is 4.50 USD.', 'price', ['c'.$this->latte($listing)->id]));

        $this->assertSame('answered', $this->respond($chat));

        $message = $this->automated($chat)->firstOrFail();
        $this->assertSame(MessageSenderKind::BUSINESS_ASSISTANT, $message->sender_kind);
        $this->assertSame((int) $owner->id, (int) $message->sender_user_id);
        $this->assertSame('A latte is 4.50 USD.', $message->body);
        $this->assertSame(['kind' => 'answer', 'businessName' => 'Bean There'], $message->metadata['assistant']);

        // Both sides see it flagged and as the business, not the owner as a person.
        $forCustomer = collect($this->actingAs($customer)->getJson("/api/conversations/{$chat}/messages")->assertOk()->json('messages'))->firstWhere('id', (string) $message->id);
        $this->assertTrue($forCustomer['automated']);
        $this->assertSame('business_assistant', $forCustomer['senderKind']);
        $this->assertSame('Bean There', $forCustomer['senderName']);
        $this->assertFalse($forCustomer['isOutgoing']);
        $forOwner = collect($this->actingAs($owner)->getJson("/api/conversations/{$chat}/messages")->assertOk()->json('messages'))->firstWhere('id', (string) $message->id);
        $this->assertTrue($forOwner['automated']);
        $this->assertSame('Bean There', $forOwner['senderName']);
        // A message a person wrote has no such keys.
        $human = collect($this->actingAs($owner)->getJson("/api/conversations/{$chat}/messages")->json('messages'))->firstWhere('senderUserId', $customer->id);
        $this->assertArrayNotHasKey('automated', $human);

        // The customer gets an unread (and the normal push path); the owner's count is untouched.
        $this->assertSame(1, $this->unread($customer, $chat));
        $this->assertSame($ownerUnread, $this->unread($owner, $chat));
        $this->assertGreaterThan(0, $ownerUnread);
        $this->assertNull(ConversationParticipant::query()->where('conversation_id', $chat)->where('user_id', $owner->id)->value('last_read_at'));

        // The prompt carried the catalog price and the customer's words as data, never in the system message.
        Http::assertSent(function (Request $request) {
            $system = (string) data_get($request->data(), 'messages.0.content');
            $user = (string) data_get($request->data(), 'messages.1.content');

            return ! str_contains($system, 'Bean There') && str_contains($user, '4.50 USD') && str_contains($user, 'How much is a latte?');
        });
    }

    public function test_automated_messages_never_count_as_the_owners_reply(): void
    {
        $this->enable();
        config(['gocha.attention.enabled' => true]);
        [$owner, , $customer, $chat] = $this->shop();
        $asked = $this->say($customer, $chat, 'Can you hold a table for us tonight?');
        CatchUpBrief::query()->create([
            'user_id' => $owner->id, 'conversation_id' => $chat, 'summary' => 'A recap.', 'attention' => [], 'plans' => [],
            'priority' => 'high', 'source_message_id' => $asked->id, 'generated_at' => now(),
            'items' => [['kind' => 'needs_attention', 'reason' => 'They asked for a table.', 'messageId' => $asked->id, 'signal' => 'question']],
        ]);
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));
        $this->assertSame('answered', $this->respond($chat));

        // 4-06: the owner's open question stays open after the automated reply.
        $this->actingAs($owner)->getJson('/api/catch-up')->assertOk()->assertJsonPath('needsAttention.0.messageId', (string) $asked->id);
        // Catch Up and suggested replies never put it in a prompt as the owner's words.
        $this->assertSame(0, VisibleMessages::query($chat, $owner)->whereNotNull('sender_kind')->count());
        $this->assertSame(1, VisibleMessages::query($chat, $owner)->count());

        // Retrieval never indexes it under the owner.
        $this->assertSame([], RetrievalSources::textsOf($this->automated($chat)->firstOrFail()));
        $this->assertNotSame([], RetrievalSources::textsOf($asked));

        // The assistant's own "owner replied recently" rule ignores it: a new question is answered.
        $this->travel(1)->minutes();
        $this->say($customer, $chat, 'And on Saturday?');
        $this->assertSame('answered', $this->respond($chat));

        // A message the owner writes by hand resolves the question.
        $this->say($owner, $chat, 'Yes, see you at 8.');
        $this->actingAs($owner)->getJson('/api/catch-up')->assertOk()->assertJsonCount(0, 'needsAttention');
    }

    // --------------------------------------------------- grounding and hand-over

    public function test_an_ungrounded_answer_hands_over_once_per_window_and_tells_the_owner(): void
    {
        $this->enable();
        config(['gocha.push.enabled' => true]);
        [$owner, , $customer, $chat] = $this->shop(language: 'es');
        $this->say($customer, $chat, '¿Cuánto cuesta un capuchino?');
        // A price the catalog does not have.
        $this->fakeAnswer($this->good('Un capuchino cuesta 3.95 USD.', 'price'));

        $this->assertSame('handed_over', $this->respond($chat));

        $handover = $this->automated($chat)->firstOrFail();
        $this->assertSame(BusinessAssistantCopy::handover('es'), $handover->body);
        $this->assertSame('handover', $handover->metadata['assistant']['kind']);
        Queue::assertPushed(SendCommercePushes::class, fn (SendCommercePushes $job) => $job->userIds === [(int) $owner->id]
            && $job->messageId === (int) $handover->id && $job->actorId === null && $job->body === BusinessAssistantCopy::OWNER_PUSH);

        // Inside the window: no second notice, and no model call at all.
        Http::assertSentCount(1);
        $this->travel(5)->minutes();
        $this->say($customer, $chat, '¿Hola?');
        $this->assertSame('after_handover', $this->respond($chat));
        $this->assertSame(1, $this->automated($chat)->count());
        Http::assertSentCount(1);

        // After the window the assistant is back.
        $this->travel(61)->minutes();
        $this->say($customer, $chat, '¿A qué hora abren?');
        $this->fakeAnswer($this->good('Abrimos a las 08:00.', 'hours'));
        $this->assertSame('answered', $this->respond($chat));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function answersThatHandOver(): array
    {
        return [
            'order status topic' => [['action' => 'answer', 'topic' => 'order_status', 'reply' => 'Your order is on its way.', 'items' => []]],
            'refund topic' => [['action' => 'answer', 'topic' => 'refund', 'reply' => 'Sure.', 'items' => []]],
            'complaint topic' => [['action' => 'answer', 'topic' => 'complaint', 'reply' => 'Sorry!', 'items' => []]],
            'the model hands over' => [['action' => 'handover', 'topic' => 'general', 'reply' => '', 'items' => []]],
            'an action claimed' => [['action' => 'answer', 'topic' => 'catalog', 'reply' => 'I have reserved a latte for you.', 'items' => []]],
            'another link' => [['action' => 'answer', 'topic' => 'general', 'reply' => 'See https://evil.example/deal', 'items' => []]],
            'another phone number' => [['action' => 'answer', 'topic' => 'contact', 'reply' => 'Call +44 7700 900123.', 'items' => []]],
            'an unknown item' => [['action' => 'answer', 'topic' => 'catalog', 'reply' => 'Yes, we have tea.', 'items' => ['c999999']]],
            'wrong shape' => [['answer' => 'We open at 8.']],
        ];
    }

    /** @dataProvider answersThatHandOver */
    public function test_out_of_scope_or_ungrounded_answers_hand_over(array $answer): void
    {
        $this->enable();
        [, , $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'A question');
        $this->fakeAnswer($answer);

        $this->assertSame('handed_over', $this->respond($chat));
        $this->assertSame(BusinessAssistantCopy::handover('en'), $this->automated($chat)->firstOrFail()->body);
    }

    public function test_an_answer_that_is_not_json_hands_over_and_an_outage_sends_nothing(): void
    {
        $this->enable();
        [, , $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'A question');
        Http::fake(['https://api.openai.com/v1/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => 'not json']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2]], 200)
            ->push(['error' => ['message' => 'down']], 503)]);

        $this->assertSame('handed_over', $this->respond($chat));

        Cache::forget(BusinessAssistantResponder::handoverKey($chat));
        $this->travel(2)->minutes();
        $this->say($customer, $chat, 'Another one');
        // Soft: no reply, no error to anyone.
        $this->assertSame('failed', $this->respond($chat));
        $this->assertSame(1, $this->automated($chat)->count());
    }

    // ------------------------------------------- business state and consent

    /**
     * @return array<string, array{0: string}>
     */
    public static function closedStatuses(): array
    {
        return [
            'suspended' => [BusinessListingStatus::SUSPENDED],
            'unpublished' => [BusinessListingStatus::UNPUBLISHED],
            'pending review' => [BusinessListingStatus::PENDING_REVIEW],
        ];
    }

    /** @dataProvider closedStatuses */
    public function test_a_business_that_is_not_approved_gets_no_reply(string $status): void
    {
        $this->enable();
        [, $listing, $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'What time do you open?');
        $listing->forceFill(['status' => $status])->save();
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));

        $this->assertSame('inactive', $this->respond($chat));
        Http::assertNothingSent();
        $this->assertSame(0, $this->automated($chat)->count());
    }

    public function test_a_suspension_or_switch_off_while_the_model_answers_stops_it(): void
    {
        $this->enable();
        [, $listing, $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'What time do you open?');
        $this->duringCall = fn () => BusinessListing::query()->whereKey($listing->id)->update(['status' => BusinessListingStatus::SUSPENDED]);
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));

        $this->assertSame('inactive', $this->respond($chat));
        $this->assertSame(0, $this->automated($chat)->count());

        BusinessListing::query()->whereKey($listing->id)->update(['status' => BusinessListingStatus::APPROVED]);
        $this->duringCall = fn () => BusinessListing::query()->whereKey($listing->id)->update(['assistant_enabled' => false]);
        $this->assertSame('inactive', $this->respond($chat));
        $this->assertSame(0, $this->automated($chat)->count());
    }

    public function test_a_customer_without_consent_gets_no_model_call(): void
    {
        $this->enable();
        // Agreed to the shipped wording only; the feature needs version 2.
        [, , $customer, $chat] = $this->shop(consent: 'aiEnabled');
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));
        $this->say($customer, $chat, 'What time do you open?');
        $this->assertSame('consent', $this->respond($chat));

        // AI off altogether.
        $customer->forceFill(['ai_features_enabled' => false])->save();
        $this->assertSame('consent', $this->respond($chat));

        Http::assertNothingSent();
        $this->assertSame(0, $this->automated($chat)->count());
    }

    public function test_a_withdrawal_while_the_model_answers_sends_nothing(): void
    {
        $this->enable();
        [, , $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'What time do you open?');
        $this->duringCall = fn () => User::query()->whereKey($customer->id)->update(['ai_features_enabled' => false]);
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));

        $this->assertSame('consent', $this->respond($chat));
        $this->assertSame(0, $this->automated($chat)->count());
    }

    public function test_a_block_or_a_closed_chat_gets_no_reply(): void
    {
        $this->enable();
        [$owner, $listing, $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'What time do you open?');
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));

        UserBlock::query()->create(['blocker_user_id' => $owner->id, 'blocked_user_id' => $customer->id]);
        $this->assertSame('unavailable', $this->respond($chat));
        UserBlock::query()->delete();

        $listing->forceFill(['chat_enabled' => false])->save();
        $this->assertSame('inactive', $this->respond($chat));
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------ budget

    public function test_budget_and_caps_end_softly_with_no_reply(): void
    {
        $this->enable();
        [, $listing, $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'What time do you open?');
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));

        // The feature's daily budget is spent: the gate refuses before anything is sent.
        config(['gocha.ai_pipeline.features.business_assistant.daily_micros' => 1]);
        $this->assertSame('refused', $this->respond($chat));
        Http::assertNothingSent();

        // The business's own daily call cap.
        config(['gocha.ai_pipeline.features.business_assistant.daily_micros' => 1_000_000, 'gocha.business_assistant.max_calls_per_business_day' => 1]);
        Cache::put('business-assistant:calls:business:'.$listing->id.':'.now()->format('Ymd'), 1, 3600);
        $this->assertSame('capped', $this->respond($chat));

        // The conversation's hourly cap.
        config(['gocha.business_assistant.max_calls_per_business_day' => 200, 'gocha.business_assistant.max_calls_per_conversation_hour' => 1]);
        Cache::put('business-assistant:calls:conversation:'.$chat.':'.now()->format('YmdH'), 1, 3600);
        $this->assertSame('capped', $this->respond($chat));

        Http::assertNothingSent();
        $this->assertSame(0, $this->automated($chat)->count());
    }

    public function test_a_paid_call_is_in_the_ledger_for_the_customer_and_counted_for_the_business(): void
    {
        $this->enable();
        [, $listing, $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'What time do you open?');
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));

        $this->assertSame('answered', $this->respond($chat));

        $this->assertDatabaseHas('ai_usage_ledger', ['feature' => 'business_assistant', 'user_id' => $customer->id, 'conversation_id' => $chat, 'status' => 'settled']);
        $this->assertSame(1, (int) Cache::get('business-assistant:calls:business:'.$listing->id.':'.now()->format('Ymd')));
    }

    // ------------------------------------------------------------ purges

    public function test_consent_withdrawal_deletes_the_automated_answers_but_not_the_owners_messages(): void
    {
        $this->enable();
        [$owner, , $customer, $chat] = $this->shop();
        $this->say($customer, $chat, 'What time do you open?');
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));
        $this->assertSame('answered', $this->respond($chat));
        $this->travel(11)->minutes();
        $byHand = $this->say($owner, $chat, 'See you soon!');

        $this->actingAs($customer)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();
        Queue::assertPushed(PurgeAiDerivedData::class);
        (new PurgeAiDerivedData((int) $customer->id, now()->getTimestamp()))->handle();

        $automated = $this->automated($chat)->firstOrFail();
        $this->assertNotNull($automated->deleted_at);
        $this->assertSame('', $automated->body);
        $this->assertNull($automated->metadata);
        $this->assertSame('See you soon!', $byHand->fresh()->body);
        $this->assertNull($byHand->fresh()->deleted_at);
        // Gone from both sides' message lists.
        $ids = collect($this->actingAs($owner)->getJson("/api/conversations/{$chat}/messages")->json('messages'))->pluck('id')->all();
        $this->assertNotContains((string) $automated->id, $ids);
    }

    public function test_account_deletion_deletes_the_automated_answers_to_that_customer(): void
    {
        $this->enable();
        [$owner, , $customer, $chat] = $this->shop();
        $other = User::factory()->aiAlwaysOn()->create();
        [, , , $otherChat] = $this->shop(customer: $other, owner: $owner);
        $this->say($customer, $chat, 'What time do you open?');
        $this->say($other, $otherChat, 'What time do you open?');
        $this->fakeAnswer($this->good('We open at 08:00.', 'hours'));
        $this->assertSame('answered', $this->respond($chat));
        $this->assertSame('answered', $this->respond($otherChat));

        app(AccountDeletionService::class)->delete($customer);

        $this->assertSame(0, $this->automated($chat)->count());
        $this->assertSame(1, $this->automated($otherChat)->count());
    }

    // ------------------------------------------------------------ helpers

    private function enable(): void
    {
        $this->enableAiPipeline();
        config(['gocha.business_assistant.enabled' => true]);
    }

    /**
     * An approved shop with the assistant on (or off with null), a latte on
     * the catalog, and a customer's business chat with it.
     *
     * @return array{0: User, 1: BusinessListing, 2: User, 3: int}
     */
    private function shop(?bool $assistant = true, string $language = 'en', string $consent = 'aiAlwaysOn', ?User $customer = null, ?User $owner = null): array
    {
        $owner ??= User::factory()->aiAlwaysOn()->create(['name' => 'Olive Owner']);
        $listing = $owner->ownedBusinessListings()->first();
        if ($listing === null) {
            $listing = $this->listing($owner);
            $listing->forceFill([
                'name' => 'Bean There',
                'website' => 'https://beanthere.example',
                'phone' => '+1 555 010 2233',
                'opening_hours' => [['day' => 'sat', 'opens' => '08:00', 'closes' => '14:00']],
                'assistant_enabled' => (bool) $assistant,
            ])->save();
            $this->product($listing, ['name' => 'Latte', 'price_minor' => 450]);
        }
        $customer ??= User::factory()->{$consent}()->create(['language' => $language]);
        $chat = (int) $this->actingAs($customer)->postJson("/api/businesses/{$listing->id}/conversation")->assertSuccessful()->json('conversation.id');

        return [$owner, $listing->fresh(), $customer, $chat];
    }

    private function latte(BusinessListing $listing): \App\Models\CatalogItem
    {
        return \App\Models\CatalogItem::query()->where('business_listing_id', $listing->id)->where('name', 'Latte')->firstOrFail();
    }

    private function say(User $from, int $chat, string $text): Message
    {
        $this->actingAs($from)->postJson("/api/conversations/{$chat}/messages", ['text' => $text])->assertCreated();

        return Message::query()->where('conversation_id', $chat)->latest('id')->firstOrFail();
    }

    private function respond(int $chat): string
    {
        return app(BusinessAssistantResponder::class)->respond($chat);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Message> */
    private function automated(int $chat)
    {
        return Message::query()->where('conversation_id', $chat)->whereNotNull('sender_kind');
    }

    private function unread(User $user, int $chat): int
    {
        return (int) ConversationParticipant::query()->where('conversation_id', $chat)->where('user_id', $user->id)->value('unread_count');
    }

    /**
     * @param  list<string>  $items
     * @return array<string, mixed>
     */
    private function good(string $reply, string $topic = 'general', array $items = []): array
    {
        return ['action' => 'answer', 'topic' => $topic, 'reply' => $reply, 'items' => $items];
    }

    /**
     * One stub for the whole test; it answers with whatever was set last.
     *
     * @param  array<string, mixed>  $answer
     */
    private function fakeAnswer(array $answer): void
    {
        if ($this->answer === null) {
            Http::fake(['https://api.openai.com/v1/chat/completions' => function () {
                if ($this->duringCall !== null) {
                    ($this->duringCall)();
                }

                return Http::response([
                    'choices' => [['message' => ['content' => json_encode($this->answer)]]],
                    'usage' => ['prompt_tokens' => 800, 'completion_tokens' => 60],
                ], 200);
            }]);
        }
        $this->answer = $answer;
    }
}
