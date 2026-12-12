<?php

namespace Tests\Feature;

use App\Jobs\Ai\PurgeAiDerivedData;
use App\Models\CatchUpBrief;
use App\Models\CatchUpOverview;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\MessageTranscript;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\CatchUp\CatchUpBriefGenerator;
use App\Services\CatchUp\CatchUpOverviewGenerator;
use App\Services\CatchUp\Items\CatchUpItem;
use App\Services\CatchUp\Items\CatchUpItemSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * The PR #118 review of the 4-05 Catch Up upgrade: the overall summary is
 * checked when it is read, broadcast-list recipients get nothing of the list,
 * the shipped `attention` list holds only "needs attention", a translation
 * does not re-run a brief, purges reach readers who left, and the run cap
 * counts every paid overview call. OpenAI is faked.
 */
class CatchUpUpgradeReviewTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    private const OVERALL = 'OVERALL-SUMMARY of the chats.';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    // ------------------------------------------------- H1: the overview at read time

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function staleOverviewEvents(): array
    {
        // [event, whether the stale row is deleted (true) or only hidden (false)]
        return [
            'the reader blocks a sender' => ['block', true],
            'a sender blocks the reader' => ['blocked_by', true],
            'a message is deleted for everyone' => ['delete_for_everyone', true],
            'the reader leaves a chat' => ['leave', true],
            'the pipeline flag is off' => ['flag_off', false],
            'the overview kill switch is off' => ['kill_switch', false],
        ];
    }

    /** @dataProvider staleOverviewEvents */
    public function test_a_stale_overview_is_hidden_at_once(string $event, bool $deleted): void
    {
        ['alice' => $alice, 'bob' => $bob, 'withBob' => $withBob, 'group' => $group, 'bobMessage' => $bobMessage] = $this->aliceWithOverview();

        match ($event) {
            'block' => UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $bob->id]),
            'blocked_by' => UserBlock::query()->create(['blocker_user_id' => $bob->id, 'blocked_user_id' => $alice->id]),
            'delete_for_everyone' => $this->actingAs($bob)->postJson("/api/conversations/{$withBob}/messages/{$bobMessage->id}/delete", ['scope' => 'everyone'])->assertSuccessful(),
            'leave' => ConversationParticipant::query()->where('conversation_id', $group)->where('user_id', $alice->id)->delete(),
            'flag_off' => config(['gocha.ai_pipeline.enabled' => false]),
            'kill_switch' => config(['gocha.catch_up.overview.enabled' => false]),
        };

        $payload = $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->json();
        $this->assertNull($payload['overall']);
        $this->assertNotSame(self::OVERALL, $payload['briefing']);

        // A stale overview goes, so the next sweep writes it again; a switch only hides it.
        $this->assertSame(! $deleted, CatchUpOverview::query()->where('user_id', $alice->id)->exists());
    }

    public function test_after_a_block_the_next_sweep_rewrites_the_overview_without_that_chat(): void
    {
        ['alice' => $alice, 'bob' => $bob, 'withBob' => $withBob] = $this->aliceWithOverview();
        UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $bob->id]);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->assertJsonPath('overall', null);

        $before = count(Http::recorded());
        $this->travel(1)->minutes();
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        // Only Bob's words were in that chat: Alice's brief of it is gone, a new overview is written.
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $alice->id, 'conversation_id' => $withBob]);
        $overviewPrompts = $this->overviewPrompts(Http::recorded()->slice($before)->all());
        $this->assertCount(1, $overviewPrompts);
        $this->assertStringNotContainsString('SUMMARY-BOB', $overviewPrompts[0]);
        $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->assertJsonPath('overall.summary', self::OVERALL);
    }

    public function test_leaving_a_chat_makes_the_overview_due_without_a_read(): void
    {
        ['alice' => $alice, 'group' => $group] = $this->aliceWithOverview();
        ConversationParticipant::query()->where('conversation_id', $group)->where('user_id', $alice->id)->delete();

        $this->travel(16)->minutes();
        $this->assertContains((int) $alice->id, app(CatchUpOverviewGenerator::class)->dueReaderIds(10));

        $before = count(Http::recorded());
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        $prompts = $this->overviewPrompts(Http::recorded()->slice($before)->all());
        $this->assertCount(1, $prompts);
        $this->assertStringNotContainsString('SUMMARY-GROUP', $prompts[0]);
        $this->assertSame(2, (int) CatchUpOverview::query()->where('user_id', $alice->id)->value('conversation_count'));
    }

    public function test_deleting_a_brief_deletes_the_readers_overview(): void
    {
        ['alice' => $alice, 'carol' => $carol, 'withCarol' => $withCarol] = $this->aliceWithOverview();

        // Carol turns AI off: nothing of hers may be summarized, so Alice's brief of that chat goes.
        $carol->forceFill(['ai_features_enabled' => false])->save();
        $this->travel(1)->minutes();
        app(CatchUpBriefGenerator::class)->refreshParticipant(
            ConversationParticipant::query()->where('conversation_id', $withCarol)->where('user_id', $alice->id)->firstOrFail(),
            'test',
        );

        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $alice->id, 'conversation_id' => $withCarol]);
        $this->assertDatabaseMissing('catch_up_overviews', ['user_id' => $alice->id]);
    }

    public function test_an_overview_of_older_briefs_is_hidden_when_the_reader_leaves_a_chat(): void
    {
        // Briefs from before the review fixes have no source message list: only the
        // chat access rule can tell that one of them no longer counts.
        $this->enableAiPipeline();
        [$alice, $bob, $carol, $dave] = $this->people(4);
        $chats = [];
        foreach ([$bob, $carol, $dave] as $other) {
            $chats[] = $chat = $this->startAiConversation($alice, $other);
            CatchUpBrief::query()->create([
                'user_id' => $alice->id, 'conversation_id' => $chat, 'summary' => 'Older brief.', 'attention' => [],
                'plans' => [], 'priority' => 'low', 'generated_at' => now(),
            ]);
        }
        $this->fakeChats();
        $this->assertSame(CatchUpOverviewGenerator::WRITTEN, app(CatchUpOverviewGenerator::class)->refresh($alice, 'test'));
        $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->assertJsonPath('overall.summary', self::OVERALL);

        ConversationParticipant::query()->where('conversation_id', $chats[2])->where('user_id', $alice->id)->delete();

        $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->assertJsonPath('overall', null);
    }

    public function test_open_items_in_the_overview_prompt_pass_the_read_time_check(): void
    {
        $this->enableAiPipeline();
        [$alice, $bob, $carol] = $this->people(3);
        $withBob = $this->startAiConversation($alice, $bob);
        $withCarol = $this->startAiConversation($alice, $carol);
        $seen = $this->say($bob, $withBob, 'RAW-BOB dinner');
        $hidden = $this->say($carol, $withCarol, 'RAW-CAROL invoice');
        $this->say($carol, $withCarol, 'RAW-CAROL thanks');
        $this->fakeChats();
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        // A source (4-06 may bring its own) that cites a message Alice deleted for herself.
        $this->actingAs($alice)->postJson("/api/conversations/{$withCarol}/messages/{$hidden->id}/delete", ['scope' => 'me'])->assertSuccessful();
        $this->app->instance(CatchUpItemSource::class, new class($withBob, $withCarol, (int) $seen->id, (int) $hidden->id) implements CatchUpItemSource
        {
            public function __construct(private int $bobChat, private int $carolChat, private int $seen, private int $hidden)
            {
            }

            public function itemsFor(User $reader, Collection $briefs): array
            {
                return [
                    new CatchUpItem('a', CatchUpItem::NEEDS_ATTENTION, 'OPEN-VISIBLE reply to Bob', $this->bobChat, $this->seen),
                    new CatchUpItem('b', CatchUpItem::NEEDS_ATTENTION, 'OPEN-HIDDEN pay Carol', $this->carolChat, $this->hidden),
                ];
            }
        });

        // The sweep writes Carol's brief again without the hidden message, then the overview.
        $before = count(Http::recorded());
        $this->travel(16)->minutes();
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $prompts = $this->overviewPrompts(Http::recorded()->slice($before)->all());
        $this->assertCount(1, $prompts);
        $this->assertStringContainsString('OPEN-VISIBLE', $prompts[0]);
        $this->assertStringNotContainsString('OPEN-HIDDEN', $prompts[0]);
    }

    // ------------------------------------------------- H2: broadcast lists

    public function test_broadcast_list_recipients_get_no_brief_item_or_overview_input(): void
    {
        $this->enableAiPipeline();
        $owner = User::factory()->aiEnabled()->create(['name' => 'Owner']);
        [$bob, $carol] = $this->people(2);
        $list = (int) $this->actingAs($owner)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $sale = $this->say($owner, $list, 'LIST-SALE today');
        $withCarol = $this->startAiConversation($bob, $carol);
        $this->say($carol, $withCarol, 'RAW-CAROL hello');
        $this->fakeChats();

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        // The owner has a brief of the list; no recipient does.
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $owner->id, 'conversation_id' => $list]);
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $bob->id, 'conversation_id' => $list]);
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $carol->id, 'conversation_id' => $list]);

        // A recipient brief written before the fix: never read, never in an overview.
        CatchUpBrief::query()->create([
            'user_id' => $bob->id, 'conversation_id' => $list, 'summary' => 'RECIPIENT-BRIEF of the list',
            'attention' => [], 'plans' => [], 'priority' => 'high', 'generated_at' => now(),
            'items' => [['kind' => 'needs_attention', 'reason' => 'LIST-ITEM', 'messageId' => $sale->id]],
            'source_message_id' => $sale->id, 'source_message_ids' => [$sale->id],
        ]);
        $bobPayload = $this->actingAs($bob)->getJson('/api/catch-up')->assertOk()->json();
        $this->assertNotContains($list, array_column($bobPayload['conversations'], 'id'));
        $this->assertNotContains('LIST-ITEM', array_column($bobPayload['needsAttention'], 'reason'));
        $this->assertNotContains('LIST-ITEM', array_column($bobPayload['attention'], 'text'));

        CatchUpOverview::query()->delete();
        $before = count(Http::recorded());
        app(CatchUpOverviewGenerator::class)->refresh($bob->fresh(), 'test');
        // Bob's two direct chats (the list's copy to him included) make his overview; the list does not.
        $prompts = $this->overviewPrompts(Http::recorded()->slice($before)->all());
        $this->assertCount(1, $prompts);
        $this->assertStringNotContainsString('RECIPIENT-BRIEF', $prompts[0]);
        $this->assertStringNotContainsString('LIST-ITEM', $prompts[0]);
        $this->assertSame(2, substr_count($prompts[0], '"chat":'));

        // The read-time check itself, whatever the source: no item of the list for a recipient.
        $listItem = new CatchUpItem('x', CatchUpItem::NEEDS_ATTENTION, 'LIST-ITEM', $list, (int) $sale->id);
        $this->assertSame([], app(\App\Services\CatchUp\Items\CatchUpItemVisibility::class)->filter($bob, [$listItem]));
        $this->assertCount(1, app(\App\Services\CatchUp\Items\CatchUpItemVisibility::class)->filter($owner, [$listItem]));

        // The pipeline path deletes it when it meets it.
        app(CatchUpBriefGenerator::class)->refreshParticipant(
            ConversationParticipant::query()->where('conversation_id', $list)->where('user_id', $bob->id)->firstOrFail(),
            'test',
        );
        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $bob->id, 'conversation_id' => $list]);

        // The owner keeps theirs.
        $this->assertContains($list, array_column($this->actingAs($owner)->getJson('/api/catch-up')->json('conversations'), 'id'));
    }

    public function test_the_migration_deletes_only_recipient_briefs_of_broadcast_lists(): void
    {
        $owner = User::factory()->aiEnabled()->create();
        [$bob, $carol] = $this->people(2);
        $list = (int) $this->actingAs($owner)->postJson('/api/conversations', [
            'type' => 'broadcast', 'name' => 'Customers', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $dm = $this->startAiConversation($bob, $carol);
        foreach ([[$owner, $list], [$bob, $list], [$carol, $list], [$bob, $dm]] as [$reader, $chat]) {
            CatchUpBrief::query()->create([
                'user_id' => $reader->id, 'conversation_id' => $chat, 'summary' => 'x', 'attention' => [],
                'plans' => [], 'priority' => 'low', 'generated_at' => now(),
            ]);
        }

        $migration = require database_path('migrations/2026_12_12_000001_delete_broadcast_recipient_catch_up_briefs.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $owner->id, 'conversation_id' => $list]);
        $this->assertDatabaseHas('catch_up_briefs', ['user_id' => $bob->id, 'conversation_id' => $dm]);
        $this->assertDatabaseCount('catch_up_briefs', 2);
    }

    // ------------------------------------------------- M1 + L2: the shipped `attention`

    public function test_the_shipped_attention_list_holds_only_needs_attention_items(): void
    {
        [$alice, $bob] = $this->people(2);
        $chat = $this->startAiConversation($alice, $bob);
        $asked = $this->say($bob, $chat, 'Can you send the contract?');
        $promised = $this->say($alice, $chat, 'I will check the venue tomorrow');
        $this->fakeBrief([
            ['kind' => 'follow_up', 'reason' => 'Check the venue.', 'messageId' => 'm'.$promised->id],
            ['kind' => 'needs_attention', 'reason' => 'Send Bob the contract.', 'messageId' => 'm'.$asked->id],
        ]);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $brief = CatchUpBrief::query()->where('user_id', $alice->id)->firstOrFail();
        $this->assertSame(['Send Bob the contract.'], $brief->attention);
        $payload = $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->json();
        $this->assertSame(['Send Bob the contract.'], array_column($payload['attention'], 'text'));
        $this->assertSame(['Check the venue.'], array_column($payload['followUp'], 'reason'));
    }

    public function test_a_brief_with_only_follow_ups_has_no_legacy_attention(): void
    {
        [$alice, $bob] = $this->people(2);
        $chat = $this->startAiConversation($alice, $bob);
        $promised = $this->say($alice, $chat, 'I will check the venue tomorrow');
        $this->fakeBrief([['kind' => 'follow_up', 'reason' => 'Check the venue.', 'messageId' => 'm'.$promised->id]]);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $this->assertSame([], CatchUpBrief::query()->where('user_id', $alice->id)->firstOrFail()->attention);
        $payload = $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->json();
        $this->assertSame([], $payload['attention']);
        // Older builds show the briefing line as "needs attention" text: not a follow-up.
        $this->assertNotSame('Check the venue.', $payload['briefing']);
    }

    public function test_attention_strings_are_ignored_when_the_answer_has_items(): void
    {
        [$alice, $bob] = $this->people(2);
        $chat = $this->startAiConversation($alice, $bob);
        $this->say($bob, $chat, 'Hello');
        Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response($this->openAiAnswer([
            'summary' => 'A short recap.',
            // Every item points at a message the prompt did not show: all dropped.
            'items' => [['kind' => 'needs_attention', 'reason' => 'Invented.', 'messageId' => 'm987654']],
            'attention' => ['UNCHECKED-ATTENTION pay now'],
            'plans' => [],
            'priority' => 'high',
        ]), 200)]);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $brief = CatchUpBrief::query()->where('user_id', $alice->id)->firstOrFail();
        $this->assertSame([], $brief->items);
        $this->assertSame([], $brief->attention);
        $payload = $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->json();
        $this->assertStringNotContainsString('UNCHECKED-ATTENTION', (string) json_encode($payload));

        // A 4-05 brief with an empty item list never falls back to its attention column.
        $brief->update(['attention' => ['OLD-COLUMN text']]);
        $payload = $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()->json();
        $this->assertSame([], $payload['needsAttention']);
        $this->assertSame([], $payload['attention']);
    }

    // ------------------------------------------------- M2: transcripts

    public function test_translation_updates_of_a_transcript_make_no_extra_brief_call(): void
    {
        config(['gocha.ai.consent.feature_versions.transcription' => 2]);
        $alice = User::factory()->aiAlwaysOn()->create(['name' => 'Alice']);
        $bob = User::factory()->aiAlwaysOn()->create(['name' => 'Bob']);
        // Carol may not see transcripts (wording 1).
        $carol = User::factory()->aiEnabled()->create(['name' => 'Carol']);
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Voice', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $note = $this->voiceNote($bob, $group, null);
        $this->fakeBrief([]);

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        Http::assertSentCount(3);

        // Four translations of a transcript that is not there yet: nothing in any prompt changes.
        $transcript = MessageTranscript::query()->where('message_id', $note->id)->firstOrFail();
        foreach (['es', 'fr', 'de', 'it'] as $language) {
            $this->travel(1)->minutes();
            $transcript->update(['translations' => array_merge($transcript->translations ?? [], [$language => 'x'])]);
            $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        }
        Http::assertSentCount(3);

        // The transcript arrives: only the readers who may see it get a new brief (Alice, Bob).
        $this->travel(1)->minutes();
        $transcript->update(['status' => MessageTranscript::DONE, 'text' => 'LATE-WORDS']);
        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        Http::assertSentCount(5);

        // Then four translations of it: no call.
        foreach (['es', 'fr', 'de', 'it'] as $language) {
            $this->travel(1)->minutes();
            $transcript->update(['translations' => [$language => 'y']]);
            $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        }
        Http::assertSentCount(5);
    }

    // ------------------------------------------------- L1: readers who left

    public function test_withdrawal_deletes_the_overview_of_a_reader_who_left_the_chat(): void
    {
        [$alice, $bob, $carol] = $this->people(3);
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $this->say($bob, $group, 'Bob was here');
        CatchUpBrief::query()->create([
            'user_id' => $carol->id, 'conversation_id' => $group, 'summary' => 'Bob said hi.', 'attention' => [],
            'plans' => [], 'priority' => 'low', 'generated_at' => now()->subMinute(),
        ]);
        $this->overviewFor($carol);
        // Carol left; her brief of the group (and the overview made from it) stayed.
        ConversationParticipant::query()->where('conversation_id', $group)->where('user_id', $carol->id)->delete();

        $this->actingAs($bob)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();
        (new PurgeAiDerivedData((int) $bob->id))->handle();

        $this->assertDatabaseMissing('catch_up_briefs', ['user_id' => $carol->id]);
        $this->assertDatabaseMissing('catch_up_overviews', ['user_id' => $carol->id]);
    }

    public function test_account_deletion_reaches_chats_the_user_left_and_readers_who_left(): void
    {
        [$alice, $bob, $carol, $erin] = $this->people(4);
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$bob->id, $carol->id],
        ])->assertCreated()->json('conversation.id');
        $this->say($bob, $group, 'Bob was here');
        foreach ([$alice, $carol] as $reader) {
            CatchUpBrief::query()->create([
                'user_id' => $reader->id, 'conversation_id' => $group, 'summary' => 'Bob said hi.', 'attention' => [],
                'plans' => [], 'priority' => 'low', 'generated_at' => now(),
            ]);
            $this->overviewFor($reader);
        }
        $this->overviewFor($erin);
        // Bob and Carol both left the group.
        ConversationParticipant::query()->where('conversation_id', $group)->whereIn('user_id', [$bob->id, $carol->id])->delete();

        $this->actingAs($bob)->postJson('/api/account/delete', ['confirm' => 'DELETE'])->assertSuccessful();

        $this->assertDatabaseMissing('catch_up_briefs', ['conversation_id' => $group]);
        $this->assertDatabaseMissing('catch_up_overviews', ['user_id' => $alice->id]);
        $this->assertDatabaseMissing('catch_up_overviews', ['user_id' => $carol->id]);
        $this->assertDatabaseHas('catch_up_overviews', ['user_id' => $erin->id]);
    }

    // ------------------------------------------------- L3: run cap and due readers

    public function test_a_discarded_overview_counts_toward_the_run_cap(): void
    {
        $this->enableAiPipeline();
        config(['gocha.catch_up.overview.max_per_run' => 1]);
        [$alice, $bob, $carol, $erin] = $this->people(4);
        foreach ([[$alice, $bob], [$alice, $carol], [$erin, $bob], [$erin, $carol]] as [$reader, $other]) {
            $this->say($other, $this->startAiConversation($reader, $other), 'Hi from '.$other->name);
        }

        $overviewCalls = 0;
        Http::fake(function (Request $request) use (&$overviewCalls) {
            if ($this->isOverviewCall($request)) {
                $overviewCalls++;
                // A brief changes while the model answers: the overview is paid for and discarded.
                CatchUpBrief::query()->update(['generated_at' => now()->addSecond()]);

                return Http::response($this->openAiAnswer(['summary' => self::OVERALL]), 200);
            }

            return Http::response($this->openAiAnswer(['summary' => 'A recap.', 'items' => [], 'plans' => [], 'priority' => 'low']), 200);
        });

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();

        $this->assertSame(1, $overviewCalls);
        $this->assertDatabaseCount('catch_up_overviews', 0);
    }

    public function test_readers_with_too_few_chats_they_are_still_in_are_not_due(): void
    {
        [$alice, $bob, $carol] = $this->people(3);
        $withBob = $this->startAiConversation($alice, $bob);
        $withCarol = $this->startAiConversation($alice, $carol);
        foreach ([$withBob, $withCarol] as $chat) {
            CatchUpBrief::query()->create([
                'user_id' => $alice->id, 'conversation_id' => $chat, 'summary' => 'x', 'attention' => [],
                'plans' => [], 'priority' => 'low', 'generated_at' => now(),
            ]);
        }
        $generator = app(CatchUpOverviewGenerator::class);
        $this->assertSame([(int) $alice->id], $generator->dueReaderIds(10));

        ConversationParticipant::query()->where('conversation_id', $withCarol)->where('user_id', $alice->id)->delete();

        $this->assertSame([], $generator->dueReaderIds(10));
    }

    // ------------------------------------------------- helpers

    /**
     * Alice with three chats (Bob, Carol, a group with Dave), their briefs and
     * an overall summary that the API shows.
     *
     * @return array<string, mixed>
     */
    private function aliceWithOverview(): array
    {
        $this->enableAiPipeline();
        [$alice, $bob, $carol, $dave] = $this->people(4);
        $withBob = $this->startAiConversation($alice, $bob);
        $withCarol = $this->startAiConversation($alice, $carol);
        $group = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group', 'name' => 'Trip', 'participantUserIds' => [$dave->id],
        ])->assertCreated()->json('conversation.id');
        $bobMessage = $this->say($bob, $withBob, 'RAW-BOB dinner on Friday?');
        $this->say($carol, $withCarol, 'RAW-CAROL the invoice');
        $this->say($dave, $group, 'RAW-GROUP the trip');
        $this->fakeChats();

        $this->artisan('gocha:catch-up-generate')->assertSuccessful();
        $this->actingAs($alice)->getJson('/api/catch-up')->assertOk()
            ->assertJsonPath('overall.summary', self::OVERALL)
            ->assertJsonPath('overall.conversationCount', 3);

        return compact('alice', 'bob', 'carol', 'dave', 'withBob', 'withCarol', 'group', 'bobMessage');
    }

    /** Briefs say which chat they summarize; the overview answers OVERALL. */
    private function fakeChats(): void
    {
        Http::fake(function (Request $request) {
            if ($this->isOverviewCall($request)) {
                return Http::response($this->openAiAnswer(['summary' => self::OVERALL]), 200);
            }
            $prompt = $this->userPrompt($request);
            $summary = 'SUMMARY-OTHER.';
            foreach (['BOB', 'CAROL', 'GROUP'] as $tag) {
                if (str_contains($prompt, 'RAW-'.$tag)) {
                    $summary = 'SUMMARY-'.$tag.'.';
                    break;
                }
            }

            return Http::response($this->openAiAnswer(['summary' => $summary, 'items' => [], 'plans' => [], 'priority' => 'medium']), 200);
        });
    }

    private function isOverviewCall(Request $request): bool
    {
        return str_contains((string) data_get($request->data(), 'messages.0.content'), 'overall catch up');
    }

    /**
     * @param  array<int, array{0: Request, 1: mixed}>  $recorded
     * @return list<string>
     */
    private function overviewPrompts(array $recorded): array
    {
        return collect($recorded)
            ->filter(fn (array $pair) => $this->isOverviewCall($pair[0]))
            ->map(fn (array $pair) => $this->userPrompt($pair[0]))
            ->values()
            ->all();
    }

    private function overviewFor(User $reader): void
    {
        CatchUpOverview::query()->create([
            'user_id' => $reader->id, 'summary' => 'Overall.', 'source_fingerprint' => str_repeat('a', 64),
            'conversation_count' => 2, 'generated_at' => now(),
        ]);
    }

    /** @return list<User> */
    private function people(int $count): array
    {
        $names = ['Alice', 'Bob', 'Carol', 'Dave', 'Erin'];

        return collect(range(0, $count - 1))
            ->map(fn (int $i) => User::factory()->aiEnabled()->create(['name' => $names[$i]]))
            ->all();
    }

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
