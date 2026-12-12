<?php

namespace Tests\Feature;

use App\Jobs\Ai\PurgeAiDerivedData;
use App\Models\AiUsageLedger;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\MessageHide;
use App\Models\MessageTranscript;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\Consent\Purgers\RetrievalEmbeddingPurger;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiNotSentException;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiModelTiers;
use App\Services\Ai\Pipeline\AiPipeline;
use App\Services\Ai\Pipeline\AiPipelineRun;
use App\Services\Ai\Pipeline\Consumers\RetrievalIndexConsumer;
use App\Services\Ai\Retrieval\RetrievalIndexer;
use App\Services\Ai\Retrieval\RetrievalSearch;
use App\Services\Ai\Retrieval\RetrievalSources;
use App\Services\Ai\Retrieval\Stores\BlobVectorStore;
use App\Services\Ai\Retrieval\Stores\MariaDbVectorStore;
use App\Services\Ai\Retrieval\TextChunker;
use App\Services\Ai\Retrieval\VectorMath;
use App\Services\Ai\Retrieval\VectorQuery;
use App\Services\Ai\Retrieval\VectorStore;
use App\Services\Ai\Retrieval\VectorStoreFactory;
use App\Services\Chat\ChatRealtime;
use App\Services\Chat\MessageDeletionService;
use App\Support\MessageType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;
use Tests\Support\InteractsWithAiPipeline;
use Tests\Support\TestPrompt;
use Tests\TestCase;

/**
 * Retrieval (4-03, docs/design/ai-retrieval.md): who is indexed, who may find
 * what, what a withdrawal removes, and that every embedding passes the gate.
 * OpenAI is faked: the embeddings endpoint answers with deterministic vectors
 * (a bag of words, with a few synonyms sharing a dimension).
 */
class AiRetrievalTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    private const DIMENSIONS = 64;

    protected function setUp(): void
    {
        parent::setUp();

        // Jobs are run by hand (AiPipeline::process), so each test decides when indexing happens.
        Queue::fake();
        $this->enableAiPipeline();
        config([
            'gocha.ai_retrieval.enabled' => true,
            'gocha.ai_retrieval.store' => 'blob',
            'gocha.ai_retrieval.dimensions' => self::DIMENSIONS,
            // Only the indexer: Catch Up has its own tests.
            'gocha.ai_pipeline.consumers' => ['retrieval_index' => RetrievalIndexConsumer::class],
            // The always-on wording is live in these tests; by default it is not (version 1).
            'gocha.ai.consent.required_version' => 2,
        ]);
        $this->fakeEmbeddings();
    }

    // ------------------------------------------------------------ flag off

    public function test_with_the_flag_off_nothing_is_indexed_and_search_is_closed(): void
    {
        config(['gocha.ai_retrieval.enabled' => false]);
        [$alice, $bob, $conversationId] = $this->chat();

        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        // Even when the consumer is listed and a job runs, it checks the flag itself.
        app(AiPipeline::class)->process($conversationId);

        $this->assertDatabaseCount('ai_retrieval_chunks', 0);
        $this->assertDatabaseCount('ai_retrieval_cursors', 0);
        $this->assertDatabaseCount('ai_usage_ledger', 0);
        Http::assertNothingSent();

        $this->assertSame(RetrievalSearch::OFF, app(RetrievalSearch::class)->search($bob, 'invoice')['mode']);
        $this->actingAs($bob)->postJson('/api/ai/retrieval/search', ['q' => 'invoice'])->assertNotFound();
    }

    public function test_the_consumer_is_not_registered_and_no_consent_version_reaches_it_by_default(): void
    {
        // What config/gocha.php ships: no consumer, required consent version 1.
        $shipped = require base_path('config/gocha.php');
        $this->assertFalse($shipped['ai_retrieval']['enabled']);
        $this->assertArrayNotHasKey('retrieval_index', $shipped['ai_pipeline']['consumers']);
        $this->assertSame(2, $shipped['ai']['consent']['feature_versions']['retrieval_index']);
        $this->assertContains(RetrievalEmbeddingPurger::class, $shipped['ai']['consent']['purgers']);
        // Owner's interim decision: nothing sent before a person agreed is indexed.
        $this->assertFalse($shipped['ai_retrieval']['index']['index_before_consent']);
    }

    public function test_with_the_pipeline_off_nothing_is_indexed(): void
    {
        config(['gocha.ai_pipeline.enabled' => false]);
        [$alice, , $conversationId] = $this->chat();

        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        app(AiPipeline::class)->process($conversationId);

        $this->assertDatabaseCount('ai_retrieval_chunks', 0);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------- consent

    public function test_only_senders_on_the_needed_consent_version_are_indexed(): void
    {
        $alice = User::factory()->aiAlwaysOn()->create();
        $oldWording = User::factory()->aiEnabled()->create();
        $declined = User::factory()->create();
        $first = $this->startAiConversation($alice, $oldWording);
        $second = $this->startAiConversation($alice, $declined);

        $this->sendAiText($alice, $first, 'Alice writes about the summer holiday plans');
        $this->sendAiText($oldWording, $first, 'Old wording user talks about a secret recipe');
        $this->sendAiText($declined, $second, 'Declined user mentions a private diagnosis');
        $this->sendAiText($alice, $second, 'Alice again with the train tickets to Lisbon');
        app(AiPipeline::class)->process($first);
        app(AiPipeline::class)->process($second);

        $this->assertSame([(int) $alice->id], DB::table('ai_retrieval_chunks')->distinct()->pluck('sender_id')->map(fn ($id) => (int) $id)->all());
        $this->assertDatabaseCount('ai_retrieval_chunks', 2);

        // Nothing they wrote left the server.
        $sent = $this->embeddingInputs();
        $this->assertContains('Alice writes about the summer holiday plans', $sent);
        foreach ($sent as $input) {
            $this->assertStringNotContainsString('secret recipe', $input);
            $this->assertStringNotContainsString('private diagnosis', $input);
        }

        // Paid by the sender, as an embeddings call of the retrieval feature.
        $this->assertSame(2, AiUsageLedger::query()
            ->where('feature', AiFeature::RETRIEVAL_INDEX)
            ->where('tier', AiModelTiers::EMBEDDING)
            ->where('model', 'text-embedding-3-small')
            ->where('user_id', $alice->id)
            ->where('status', AiUsageLedger::SETTLED)
            ->count());
    }

    public function test_while_the_required_version_is_one_nobody_is_indexed(): void
    {
        // The shipped state: nobody can hold version 2, so the consumer is inert.
        config(['gocha.ai.consent.required_version' => 1]);
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversationId = $this->startAiConversation($alice, $bob);
        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => true, 'version' => 2])->assertOk();

        $this->sendAiText($alice, $conversationId, 'A long enough message about the garden party');
        app(AiPipeline::class)->process($conversationId);

        $this->assertDatabaseCount('ai_retrieval_chunks', 0);
        Http::assertNothingSent();
    }

    public function test_an_asker_without_the_needed_consent_gets_nothing(): void
    {
        $alice = User::factory()->aiAlwaysOn()->create();
        $oldWording = User::factory()->aiEnabled()->create();
        $conversationId = $this->startAiConversation($alice, $oldWording);
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        app(AiPipeline::class)->process($conversationId);
        $before = count($this->embeddingInputs());

        $found = app(RetrievalSearch::class)->search($oldWording, 'invoice');

        $this->assertSame(['mode' => RetrievalSearch::NO_CONSENT, 'results' => []], $found);
        $this->assertCount($before, $this->embeddingInputs(), 'The question must not be sent to the model.');
        $this->actingAs($oldWording)->postJson('/api/ai/retrieval/search', ['q' => 'invoice'])
            ->assertForbidden()->assertJsonPath('code', 'AI_CONSENT_REQUIRED');
    }

    public function test_content_of_a_sender_who_turned_ai_off_is_not_found_even_before_the_purge_ran(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        app(AiPipeline::class)->process($conversationId);
        $this->assertCount(1, app(RetrievalSearch::class)->search($bob, 'invoice kitchen')['results']);

        // The switch is off but the purge has not run (a slow queue).
        $alice->forceFill(['ai_features_enabled' => false, 'ai_consent_version' => null])->save();

        $this->assertDatabaseCount('ai_retrieval_chunks', 1);
        $this->assertSame([], app(RetrievalSearch::class)->search($bob, 'invoice kitchen')['results']);
    }

    public function test_a_sender_who_withdraws_while_the_model_answers_is_not_stored(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');

        Http::fake(function (Request $request) use ($alice) {
            $alice->forceFill(['ai_features_enabled' => false, 'ai_consent_version' => null])->save();

            return $this->embeddingResponse($request);
        });
        app(AiPipeline::class)->process($conversationId);

        $this->assertDatabaseCount('ai_retrieval_chunks', 0);
    }

    public function test_only_messages_sent_after_the_sender_agreed_are_indexed_also_on_reindex(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'Written before agreeing about the old apartment');
        $before = Message::query()->where('conversation_id', $conversationId)->latest('id')->firstOrFail();
        // Sent the day before she agreed to version 2.
        Message::query()->whereKey($before->id)->toBase()->update(['created_at' => now()->subDay()]);
        $this->sendAiText($alice, $conversationId, 'Written after agreeing about the new apartment');
        $after = Message::query()->where('conversation_id', $conversationId)->latest('id')->firstOrFail();

        app(AiPipeline::class)->process($conversationId);

        $indexed = fn () => DB::table('ai_retrieval_chunks')->pluck('message_id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([(int) $after->id], $indexed());
        foreach ($this->embeddingInputs() as $input) {
            $this->assertStringNotContainsString('old apartment', $input);
        }

        // A reindex walks the conversation again under the same rule.
        $this->artisan('gocha:ai-retrieval', ['action' => 'reindex', '--conversation' => $conversationId])->assertSuccessful();
        app(AiPipeline::class)->process($conversationId);
        $this->assertSame([(int) $after->id], $indexed());
        foreach ($this->embeddingInputs() as $input) {
            $this->assertStringNotContainsString('old apartment', $input);
        }

        // The owner's switch, for when the lawyer approves a backfill: then the reindex takes it.
        config(['gocha.ai_retrieval.index.index_before_consent' => true]);
        $this->artisan('gocha:ai-retrieval', ['action' => 'reindex', '--conversation' => $conversationId])->assertSuccessful();
        app(AiPipeline::class)->process($conversationId);
        $this->assertEqualsCanonicalizing([(int) $before->id, (int) $after->id], $indexed());
        $this->assertContains('Written before agreeing about the old apartment', $this->embeddingInputs());

        // And off again: the next look at the message removes what the backfill made.
        config(['gocha.ai_retrieval.index.index_before_consent' => false]);
        $this->artisan('gocha:ai-retrieval', ['action' => 'reindex', '--conversation' => $conversationId])->assertSuccessful();
        app(AiPipeline::class)->process($conversationId);
        $this->assertSame([(int) $after->id], $indexed());
    }

    public function test_a_sender_who_agreed_again_during_the_call_is_not_stored_for_what_came_before(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');

        Http::fake(function (Request $request) use ($alice) {
            // She turned AI off and on again while the model answered: her agreement is now newer than the message.
            $alice->forceFill(['ai_consent_version_agreed_at' => now()->addMinute()])->save();

            return $this->embeddingResponse($request);
        });
        app(AiPipeline::class)->process($conversationId);

        $this->assertDatabaseCount('ai_retrieval_chunks', 0);
    }

    // ---------------------------------------------- membership at query time

    public function test_a_person_who_left_a_conversation_cannot_retrieve_its_content(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $this->sendAiText($bob, $conversationId, 'Thanks, I will pay the invoice on Friday');
        app(AiPipeline::class)->process($conversationId);

        $search = app(RetrievalSearch::class);
        $this->assertCount(2, $search->search($bob, 'invoice')['results']);

        // Bob leaves. Nothing in the index changes: it never said who may read a chunk.
        $chunksBefore = DB::table('ai_retrieval_chunks')->count();
        ConversationParticipant::query()->where('conversation_id', $conversationId)->where('user_id', $bob->id)->delete();

        $found = $search->search($bob, 'invoice');
        $this->assertSame(RetrievalSearch::KEYWORD_ONLY, $found['mode']);
        $this->assertSame([], $found['results']);
        // Also when he names the conversation, and for his own old messages in it.
        $this->assertSame([], $search->search($bob, 'pay the invoice on Friday', ['conversationId' => $conversationId])['results']);
        $this->actingAs($bob)->postJson('/api/ai/retrieval/search', ['q' => 'invoice', 'conversationId' => $conversationId])
            ->assertOk()->assertJsonPath('results', []);
        $this->assertSame($chunksBefore, DB::table('ai_retrieval_chunks')->count());

        // Alice, still a member, finds both.
        $this->assertCount(2, $search->search($alice, 'invoice')['results']);
    }

    public function test_a_stranger_finds_nothing_and_the_vector_store_is_only_asked_about_the_askers_conversations(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $carol = User::factory()->aiAlwaysOn()->create();
        $dave = User::factory()->aiAlwaysOn()->create();
        $other = $this->startAiConversation($carol, $dave);
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $this->sendAiText($carol, $other, 'Carol and Dave discuss the weather in Porto');
        app(AiPipeline::class)->process($conversationId);
        app(AiPipeline::class)->process($other);

        $this->assertSame([], app(RetrievalSearch::class)->search($carol, 'invoice kitchen')['results']);

        // The store itself never returns a row outside the conversations it was given.
        $store = app(VectorStore::class);
        $vector = VectorMath::normalize($this->vectorFor('invoice kitchen'));
        $hits = $store->nearest($vector, new VectorQuery([$other], 'text-embedding-3-small', self::DIMENSIONS, 10, 100));
        $this->assertSame([$other], array_values(array_unique(array_map(fn ($hit) => $hit->conversationId, $hits))));
        $this->assertSame([], $store->nearest($vector, new VectorQuery([], 'text-embedding-3-small', self::DIMENSIONS, 10, 100)));
    }

    public function test_hidden_and_locked_chats_are_left_out(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        app(AiPipeline::class)->process($conversationId);

        ConversationParticipant::query()->where('conversation_id', $conversationId)->where('user_id', $bob->id)->update(['is_locked' => true]);

        $this->assertSame([], app(RetrievalSearch::class)->search($bob, 'invoice')['results']);
        $this->assertCount(1, app(RetrievalSearch::class)->search($alice, 'invoice')['results']);
    }

    // ------------------------------------------- deleted, hidden, blocked

    public function test_deleted_hidden_and_blocked_content_is_excluded(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $this->sendAiText($alice, $conversationId, 'The invoice for the bathroom follows tomorrow');
        $this->sendAiText($alice, $conversationId, 'The invoice for the garden is already paid');
        app(AiPipeline::class)->process($conversationId);
        [$kitchen, $bathroom, $garden] = Message::query()->where('conversation_id', $conversationId)->orderBy('id')->get()->all();

        $search = app(RetrievalSearch::class);
        $this->assertCount(3, $search->search($bob, 'invoice')['results']);

        // Deleted for everyone: the chunks go with the message.
        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages/{$kitchen->id}/delete", ['scope' => 'everyone'])->assertSuccessful();
        $this->assertDatabaseMissing('ai_retrieval_chunks', ['message_id' => $kitchen->id]);

        // Deleted by Bob for himself: hidden from Bob only.
        MessageHide::query()->create(['message_id' => $bathroom->id, 'user_id' => $bob->id]);

        $this->assertSame([(string) $garden->id], array_column($search->search($bob, 'invoice')['results'], 'messageId'));
        $this->assertEqualsCanonicalizing(
            [(string) $bathroom->id, (string) $garden->id],
            array_column($search->search($alice, 'invoice')['results'], 'messageId'),
        );

        // Blocked in either direction: nothing of the other person.
        UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $bob->id]);
        $this->assertSame([], $search->search($bob, 'invoice')['results']);
    }

    public function test_a_deleted_message_is_not_found_even_when_its_chunks_were_left_behind(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        app(AiPipeline::class)->process($conversationId);
        $message = Message::query()->where('conversation_id', $conversationId)->firstOrFail();

        // Deleted while retrieval was switched off: the chunk row stays behind.
        Message::query()->whereKey($message->id)->toBase()->update(['deleted_at' => now()]);
        $this->assertDatabaseCount('ai_retrieval_chunks', 1);

        $this->assertSame([], app(RetrievalSearch::class)->search($bob, 'invoice kitchen')['results']);

        // The safety net removes it; so does the next job that looks at the message.
        $this->artisan('gocha:ai-retrieval', ['action' => 'prune'])->expectsOutput('ai_retrieval_pruned=1')->assertSuccessful();
        $this->assertDatabaseCount('ai_retrieval_chunks', 0);
    }

    public function test_prune_walks_the_whole_chunk_table_in_id_ranges(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $this->sendAiText($alice, $conversationId, 'Thanks, I will pay the invoice on Friday');
        $this->sendAiText($alice, $conversationId, 'A third message that stays where it is');
        app(AiPipeline::class)->process($conversationId);
        [$first, $second, $kept] = Message::query()->where('conversation_id', $conversationId)->orderBy('id')->get()->all();
        // A chunk far beyond the first id range of the walk.
        DB::table('ai_retrieval_chunks')->where('message_id', $second->id)->update(['id' => 4321]);
        Message::query()->whereKey([$first->id, $second->id])->toBase()->update(['deleted_at' => now()]);

        $this->artisan('gocha:ai-retrieval', ['action' => 'prune'])->expectsOutput('ai_retrieval_pruned=2')->assertSuccessful();

        $this->assertSame([(int) $kept->id], DB::table('ai_retrieval_chunks')->pluck('message_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_delete_for_everyone_works_with_the_flag_on_before_the_tables_exist(): void
    {
        // Dropping tables commits on MySQL/MariaDB and would break the other tests' isolation.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Drops tables inside the test transaction: SQLite only.');
        }
        [$alice, , $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $message = Message::query()->where('conversation_id', $conversationId)->firstOrFail();
        // The flag is on, but `php artisan migrate` has not run yet.
        Schema::drop('ai_retrieval_dirty');
        Schema::drop('ai_retrieval_chunks');
        (new ReflectionProperty(MessageDeletionService::class, 'retrievalTablesExist'))->setValue(null, false);

        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages/{$message->id}/delete", ['scope' => 'everyone'])->assertSuccessful();

        $this->assertNotNull($message->fresh()->deleted_at);
    }

    // ---------------------------------------------------------- withdrawal

    public function test_withdrawing_consent_removes_the_persons_embeddings_and_only_theirs(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $this->sendAiText($bob, $conversationId, 'Thanks, I will pay the invoice on Friday');
        app(AiPipeline::class)->process($conversationId);
        $this->assertDatabaseCount('ai_retrieval_chunks', 2);

        // The real switch: AiConsent::withdraw queues the job that runs every purger in the list.
        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();
        $jobs = Queue::pushed(PurgeAiDerivedData::class);
        $this->assertCount(1, $jobs);
        $jobs->each(fn (PurgeAiDerivedData $job) => $job->handle());

        $this->assertDatabaseMissing('ai_retrieval_chunks', ['sender_id' => $alice->id]);
        $this->assertDatabaseHas('ai_retrieval_chunks', ['sender_id' => $bob->id]);
        $this->assertNull($alice->fresh()->ai_purge_pending_at);
        $this->assertSame(
            [(int) $bob->id],
            array_values(array_unique(array_column(app(RetrievalSearch::class)->search($bob, 'invoice')['results'], 'senderUserId'))),
        );
    }

    public function test_a_late_purge_keeps_embeddings_made_after_ai_was_turned_back_on(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'Written before the withdrawal about the old flat');
        app(AiPipeline::class)->process($conversationId);
        DB::table('ai_retrieval_chunks')->update(['created_at' => now()->subHours(2)]);
        $withdrawnAt = now()->subHour();

        // Indexed after they agreed again.
        $this->sendAiText($alice, $conversationId, 'Written after agreeing again about the new flat');
        app(AiPipeline::class)->process($conversationId);
        $this->assertDatabaseCount('ai_retrieval_chunks', 2);

        $purger = app(RetrievalEmbeddingPurger::class);
        $purger->purge((int) $alice->id, $withdrawnAt);
        $purger->purge((int) $alice->id, $withdrawnAt);

        $this->assertSame(1, DB::table('ai_retrieval_chunks')->count());
        $this->assertSame(
            (int) Message::query()->where('body', 'like', '%new flat%')->value('id'),
            (int) DB::table('ai_retrieval_chunks')->value('message_id'),
        );

        // Without a time everything of theirs goes.
        $purger->purge((int) $alice->id);
        $this->assertDatabaseCount('ai_retrieval_chunks', 0);
    }

    public function test_the_purge_removes_every_chunk_of_a_person_whose_ai_is_still_off_whatever_the_time(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $this->sendAiText($bob, $conversationId, 'Thanks, I will pay the invoice on Friday');
        app(AiPipeline::class)->process($conversationId);
        $fromAlice = (int) Message::query()->where('sender_user_id', $alice->id)->value('id');

        $this->actingAs($alice)->postJson('/api/profile/ai-consent', ['enabled' => false])->assertOk();
        // A row stored just after the withdrawal time was taken (the second boundary):
        // made later than the time the purge job carries.
        DB::table('ai_retrieval_chunks')->where('sender_id', $alice->id)->update(['created_at' => now()->addSeconds(2)]);
        DB::table('ai_retrieval_dirty')->insert(['message_id' => $fromAlice, 'conversation_id' => $conversationId, 'attempts' => 0, 'created_at' => now()->addSeconds(2), 'updated_at' => now()->addSeconds(2)]);
        Queue::pushed(PurgeAiDerivedData::class)->each(fn (PurgeAiDerivedData $job) => $job->handle());

        $this->assertDatabaseMissing('ai_retrieval_chunks', ['sender_id' => $alice->id]);
        $this->assertDatabaseMissing('ai_retrieval_dirty', ['message_id' => $fromAlice]);
        $this->assertDatabaseHas('ai_retrieval_chunks', ['sender_id' => $bob->id]);
    }

    // ------------------------------------------------- the gate and budgets

    public function test_a_spent_feature_budget_stops_indexing_before_anything_is_sent(): void
    {
        config(['gocha.ai_pipeline.features.retrieval_index.daily_micros' => 0]);
        [$alice, , $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');

        app(AiPipeline::class)->process($conversationId);

        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_retrieval_chunks', 0);
        $this->assertDatabaseCount('ai_retrieval_cursors', 0);
        $this->assertSame(1, (int) DB::table('ai_budget_counters')->where('scope', 'feature:retrieval_index')->value('refusals'));

        // With money again the same message is picked up: the cursor never moved.
        config(['gocha.ai_pipeline.features.retrieval_index.daily_micros' => 1_000_000]);
        app(AiPipeline::class)->process($conversationId);
        $this->assertDatabaseCount('ai_retrieval_chunks', 1);
    }

    public function test_a_persons_spent_daily_budget_puts_their_messages_aside_and_others_go_on(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        // Alice has nothing left today.
        DB::table('ai_budget_counters')->insert([
            'scope' => 'user:'.$alice->id,
            'period' => now()->utc()->format('Y-m-d'),
            'spent_micros' => (int) config('gocha.ai_pipeline.budgets.user_daily_micros'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $this->sendAiText($bob, $conversationId, 'Thanks, I will pay the invoice on Friday');

        app(AiPipeline::class)->process($conversationId);

        $this->assertSame([(int) $bob->id], DB::table('ai_retrieval_chunks')->pluck('sender_id')->map(fn ($id) => (int) $id)->all());
        $aside = DB::table('ai_retrieval_dirty')->first();
        $this->assertSame((int) Message::query()->where('sender_user_id', $alice->id)->value('id'), (int) $aside->message_id);
        $this->assertNotNull($aside->not_before);

        // Tomorrow her message is indexed from the dirty list.
        $this->travelTo(now()->utc()->addDay()->startOfDay()->addMinute());
        app(AiPipeline::class)->process($conversationId);
        $this->assertSame(2, DB::table('ai_retrieval_chunks')->count());
        $this->assertDatabaseCount('ai_retrieval_dirty', 0);
    }

    public function test_a_job_out_of_calls_keeps_the_next_day_time_of_a_sender_refused_earlier_in_it(): void
    {
        config(['gocha.ai_pipeline.job.max_calls' => 1]);
        [$alice, $bob, $conversationId] = $this->chat();
        $this->spendDailyBudget($alice);
        $this->sendAiText($alice, $conversationId, 'Alice writes about the summer holiday plans');
        $this->sendAiText($bob, $conversationId, 'Bob answers about the train tickets to Lisbon');
        $this->sendAiText($alice, $conversationId, 'Alice adds a note about the hotel booking');
        [$first, $fromBob, $second] = Message::query()->where('conversation_id', $conversationId)->orderBy('id')->get()->all();
        // The first two wait on the dirty list; the third is new (after the cursor).
        foreach ([$first, $fromBob] as $message) {
            DB::table('ai_retrieval_dirty')->insert(['message_id' => $message->id, 'conversation_id' => $conversationId, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('ai_retrieval_cursors')->insert(['conversation_id' => $conversationId, 'last_sequence' => $fromBob->sequence, 'created_at' => now(), 'updated_at' => now()]);

        // Dirty list: Alice is refused (her budget), Bob uses the job's only call.
        // History: Alice's new message meets a job with no call left.
        app(AiPipeline::class)->process($conversationId);

        $this->assertSame([(int) $bob->id], DB::table('ai_retrieval_chunks')->pluck('sender_id')->map(fn ($id) => (int) $id)->all());
        $tomorrow = now()->utc()->addDay()->startOfDay()->format('Y-m-d H:i:s');
        foreach ([$first, $second] as $message) {
            $this->assertSame($tomorrow, $this->notBefore((int) $message->id), 'Her messages wait for her next day, not for the follow-up job.');
        }
    }

    public function test_try_again_soon_never_brings_a_later_time_forward(): void
    {
        config(['gocha.ai_pipeline.job.max_calls' => 1]);
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'Alice writes about the summer holiday plans');
        $this->sendAiText($bob, $conversationId, 'Bob answers about the train tickets to Lisbon');
        [$fromAlice, $fromBob] = Message::query()->where('conversation_id', $conversationId)->orderBy('id')->get()->all();
        // Alice was refused in an earlier job today; Bob's message is due now. The
        // cursor is back at the start (a reindex), so the walk meets hers again.
        $tomorrow = now()->utc()->addDay()->startOfDay();
        DB::table('ai_retrieval_dirty')->insert([
            ['message_id' => $fromAlice->id, 'conversation_id' => $conversationId, 'attempts' => 0, 'not_before' => $tomorrow, 'created_at' => now(), 'updated_at' => now()],
            ['message_id' => $fromBob->id, 'conversation_id' => $conversationId, 'attempts' => 0, 'not_before' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        app(AiPipeline::class)->process($conversationId);

        $this->assertSame([(int) $bob->id], DB::table('ai_retrieval_chunks')->pluck('sender_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame($tomorrow->format('Y-m-d H:i:s'), $this->notBefore((int) $fromAlice->id));
    }

    public function test_an_open_breaker_stops_indexing_and_a_search_falls_back_to_keywords(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        app(AiPipeline::class)->process($conversationId);
        $this->sendAiText($alice, $conversationId, 'A second message about the car insurance');
        $sentBefore = count($this->embeddingInputs());

        Cache::put('openai:circuit', 1, 600);
        app(AiPipeline::class)->process($conversationId);
        $found = app(RetrievalSearch::class)->search($bob, 'invoice');

        $this->assertCount($sentBefore, $this->embeddingInputs());
        $this->assertDatabaseCount('ai_retrieval_chunks', 1);
        $this->assertSame(RetrievalSearch::KEYWORD_ONLY, $found['mode']);
        $this->assertSame(['keyword'], $found['results'][0]['matched']);
        // Nothing was sent, so nothing stays spent.
        $this->assertSame(0, AiUsageLedger::query()->where('status', AiUsageLedger::RESERVED)->count());
    }

    public function test_a_search_question_is_paid_by_the_asker_through_the_gate(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        app(AiPipeline::class)->process($conversationId);

        $found = app(RetrievalSearch::class)->search($bob, 'kitchen invoice');

        $this->assertSame(RetrievalSearch::HYBRID, $found['mode']);
        $row = AiUsageLedger::query()->where('feature', AiFeature::ASSISTANT_CHAT)->sole();
        $this->assertSame((int) $bob->id, (int) $row->user_id);
        $this->assertSame(AiModelTiers::EMBEDDING, $row->tier);
        $this->assertSame(AiUsageLedger::SETTLED, $row->status);
        $this->assertGreaterThan(0, (int) $row->cost_micros);
        $this->assertNull($row->conversation_id);

        // His daily budget spent: no call, keywords only.
        DB::table('ai_budget_counters')->where('scope', 'user:'.$bob->id)->update(['spent_micros' => (int) config('gocha.ai_pipeline.budgets.user_daily_micros')]);
        $again = app(RetrievalSearch::class)->search($bob, 'kitchen invoice');
        $this->assertSame(RetrievalSearch::KEYWORD_ONLY, $again['mode']);
        $this->assertCount(1, $again['results']);
        $this->assertSame(1, AiUsageLedger::query()->where('feature', AiFeature::ASSISTANT_CHAT)->count());
    }

    public function test_embeddings_cannot_be_called_with_a_chat_reservation_or_the_other_way_round(): void
    {
        [$alice] = $this->chat();
        $client = app(MeteredOpenAiClient::class);

        try {
            app(AiGate::class)->run(
                AiFeature::RETRIEVAL_INDEX,
                $alice,
                fn ($reservation) => $client->embeddingsFor($reservation, ['some text to embed'], 'test'),
                null,
                'test',
                100,
            );
            $this->fail('A chat reservation paid for an embeddings call.');
        } catch (OpenAiNotSentException $e) {
        }

        try {
            app(AiGate::class)->runEmbedding(
                AiFeature::RETRIEVAL_INDEX,
                $alice,
                fn ($reservation) => $client->chatJsonFor($reservation, TestPrompt::make('hi'), 'test'),
                null,
                'test',
                100,
            );
            $this->fail('An embeddings reservation paid for a chat call.');
        } catch (OpenAiNotSentException $e) {
        }

        // An input larger than the reservation is refused before sending.
        try {
            app(AiGate::class)->runEmbedding(
                AiFeature::RETRIEVAL_INDEX,
                $alice,
                fn ($reservation) => $client->embeddingsFor($reservation, [str_repeat('long ', 200)], 'test'),
                null,
                'test',
                10,
            );
            $this->fail('An input over its reservation was sent.');
        } catch (OpenAiNotSentException $e) {
        }

        Http::assertNothingSent();
        // All three were given back in full.
        $this->assertSame(3, AiUsageLedger::query()->where('status', AiUsageLedger::RELEASED)->count());
        $this->assertSame(0, (int) DB::table('ai_budget_counters')->sum('spent_micros'));
    }

    // -------------------------------------------------- indexing behaviour

    public function test_indexing_twice_makes_no_second_call_and_the_index_holds_no_text(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        app(AiPipeline::class)->process($conversationId);
        $calls = AiUsageLedger::query()->count();

        app(AiPipeline::class)->process($conversationId);
        DB::table('ai_retrieval_cursors')->delete();
        app(AiPipeline::class)->process($conversationId);

        $this->assertSame($calls, AiUsageLedger::query()->count());
        $this->assertDatabaseCount('ai_retrieval_chunks', 1);

        $row = (array) DB::table('ai_retrieval_chunks')->first();
        $this->assertSame(self::DIMENSIONS * 4, strlen((string) (is_resource($row['embedding']) ? stream_get_contents($row['embedding']) : $row['embedding'])));
        unset($row['embedding']);
        $this->assertStringNotContainsStringIgnoringCase('invoice', json_encode($row));
        $this->assertArrayNotHasKey('user_id', $row);
    }

    public function test_short_messages_and_other_types_are_not_embedded(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'ok');
        Message::query()->create(['conversation_id' => $conversationId, 'sender_user_id' => $alice->id, 'type' => MessageType::CALL, 'body' => 'A call log entry that is long enough']);
        app(AiPipeline::class)->process($conversationId);

        $this->assertDatabaseCount('ai_retrieval_chunks', 0);
        Http::assertNothingSent();
    }

    public function test_a_voice_transcript_and_a_file_name_are_found_and_a_removed_transcript_leaves_the_index(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $voice = Message::query()->create(['conversation_id' => $conversationId, 'sender_user_id' => $alice->id, 'type' => MessageType::VOICE, 'body' => '', 'metadata' => ['fileName' => 'voice-message.m4a']]);
        $file = Message::query()->create(['conversation_id' => $conversationId, 'sender_user_id' => $alice->id, 'type' => MessageType::FILE, 'body' => '', 'metadata' => ['fileName' => 'lease-agreement-2026.pdf', 'mediaPath' => 'chat/1/abc.pdf']]);
        app(AiPipeline::class)->process($conversationId);
        // Only the file name so far: the voice note has no transcript yet.
        $this->assertSame(['file_name'], DB::table('ai_retrieval_chunks')->pluck('source')->all());

        // The transcript arrives later (2-08) and the realtime hook marks the message.
        $transcript = MessageTranscript::query()->create(['message_id' => $voice->id, 'status' => MessageTranscript::DONE, 'text' => 'Remember to bring the automobile papers to the garage']);
        app(ChatRealtime::class)->messageUpdated($voice, 'transcript');
        $this->assertDatabaseHas('ai_retrieval_dirty', ['message_id' => $voice->id]);
        app(AiPipeline::class)->process($conversationId);

        $search = app(RetrievalSearch::class);
        // "car" is not in the text: only the vector half can find it (the fake maps car to automobile).
        $found = $search->search($bob, 'car papers garage');
        $this->assertSame((string) $voice->id, $found['results'][0]['messageId']);
        $this->assertSame('transcript', $found['results'][0]['source']);
        $this->assertSame(['semantic'], $found['results'][0]['matched']);
        $this->assertStringContainsString('automobile papers', $found['results'][0]['snippet']);

        $byName = $search->search($bob, 'lease agreement');
        $this->assertSame((string) $file->id, $byName['results'][0]['messageId']);
        $this->assertSame('file_name', $byName['results'][0]['source']);
        $this->assertEqualsCanonicalizing(['semantic', 'keyword'], $byName['results'][0]['matched']);
        // A word that is only in the storage path is not a match.
        $this->assertSame([], array_filter($search->search($bob, 'abc')['results'], fn (array $row) => $row['matched'] === ['keyword']));

        // The transcript changes: the old vector is not served for the new text, and the next job replaces it.
        $transcript->forceFill(['text' => 'Completely different words about the dentist appointment'])->save();
        $this->assertNotSame((string) $voice->id, $search->search($bob, 'car papers garage')['results'][0]['messageId'] ?? null);
        app(ChatRealtime::class)->messageUpdated($voice, 'transcript');
        app(AiPipeline::class)->process($conversationId);
        $this->assertSame((string) $voice->id, $search->search($bob, 'dentist appointment')['results'][0]['messageId']);
        $this->assertSame(1, DB::table('ai_retrieval_chunks')->where('message_id', $voice->id)->count());

        // The transcript is removed (2-08 purge): its chunk goes with the next job.
        $transcript->delete();
        app(ChatRealtime::class)->messageUpdated($voice, 'transcript');
        app(AiPipeline::class)->process($conversationId);
        $this->assertDatabaseMissing('ai_retrieval_chunks', ['message_id' => $voice->id]);
    }

    public function test_results_link_to_the_message_and_filters_apply(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $this->sendAiText($bob, $conversationId, 'Thanks, I will pay the invoice on Friday');
        app(AiPipeline::class)->process($conversationId);
        $first = Message::query()->where('sender_user_id', $alice->id)->firstOrFail();

        $response = $this->actingAs($bob)->postJson('/api/ai/retrieval/search', ['q' => 'kitchen invoice', 'senderUserId' => $alice->id, 'limit' => 5])
            ->assertOk()
            ->assertJsonPath('mode', 'hybrid')
            ->assertJsonCount(1, 'results');

        $response->assertJsonPath('results.0.messageId', (string) $first->id)
            ->assertJsonPath('results.0.conversationId', $conversationId)
            ->assertJsonPath('results.0.sequence', $first->sequence)
            ->assertJsonPath('results.0.senderUserId', $alice->id)
            ->assertJsonPath('results.0.snippet', 'The invoice for the kitchen is attached')
            ->assertJsonPath('results.0.source', 'body');

        $this->assertSame([], app(RetrievalSearch::class)->search($bob, 'invoice', ['to' => now()->subDay()])['results']);
        $this->assertSame([], app(RetrievalSearch::class)->search($bob, 'invoice', ['types' => ['file']])['results']);
        $this->postJson('/api/ai/retrieval/search', ['q' => 'x'])->assertUnprocessable();
    }

    public function test_the_endpoint_needs_a_signed_in_user_and_is_throttled(): void
    {
        $this->postJson('/api/ai/retrieval/search', ['q' => 'invoice'])->assertUnauthorized();

        $route = collect(app('router')->getRoutes())->first(fn ($route) => $route->uri() === 'api/ai/retrieval/search');
        $this->assertContains('auth:sanctum', $route->gatherMiddleware());
        $this->assertContains('throttle:20,1', $route->gatherMiddleware());
    }

    public function test_a_long_text_is_cut_into_overlapping_chunks_that_map_back_to_the_source(): void
    {
        $text = trim(str_repeat('Sentence number one about the lease. Another line about the deposit! ', 40));

        $chunks = TextChunker::chunk($text, 300, 50);

        $this->assertGreaterThan(5, count($chunks));
        $covered = 0;
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(300, $chunk['length']);
            $this->assertSame(mb_substr($text, $chunk['start'], $chunk['length']), $chunk['text']);
            $this->assertLessThanOrEqual($covered, $chunk['start'], 'A gap between chunks.');
            $covered = $chunk['start'] + $chunk['length'];
        }
        $this->assertSame(mb_strlen($text), $covered);
        $this->assertSame([['start' => 0, 'length' => 5, 'text' => 'short']], TextChunker::chunk('short'));
        $this->assertSame([], TextChunker::chunk("  \n "));
    }

    public function test_keyword_matches_of_senders_without_consent_do_not_use_up_the_limit(): void
    {
        config(['gocha.ai_retrieval.search.keyword_limit' => 2, 'gocha.ai_retrieval.search.keyword_pages' => 1]);
        [$alice, $bob, $conversationId] = $this->chat();
        $oldWording = User::factory()->aiEnabled()->create();
        $other = $this->startAiConversation($bob, $oldWording);
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        foreach ([1, 2, 3] as $i) {
            $this->sendAiText($oldWording, $other, "Another invoice reminder, number {$i}");
        }
        // Keywords only.
        Cache::put('openai:circuit', 1, 600);

        $found = app(RetrievalSearch::class)->search($bob, 'invoice');

        $this->assertSame(RetrievalSearch::KEYWORD_ONLY, $found['mode']);
        $this->assertSame(
            [(string) Message::query()->where('sender_user_id', $alice->id)->value('id')],
            array_column($found['results'], 'messageId'),
        );
    }

    public function test_keyword_matches_dropped_after_sql_are_refilled_from_older_pages(): void
    {
        config(['gocha.ai_retrieval.search.keyword_limit' => 1, 'gocha.ai_retrieval.search.keyword_pages' => 3]);
        [$alice, $bob, $conversationId] = $this->chat();
        $this->sendAiText($alice, $conversationId, 'The quarterly report is in the abc folder');
        foreach ([1, 2] as $i) {
            // The word is only in the storage path: the LIKE matches, the check after it does not.
            Message::query()->create(['conversation_id' => $conversationId, 'sender_user_id' => $alice->id, 'type' => MessageType::FILE, 'body' => '', 'metadata' => ['fileName' => "scan-{$i}.pdf", 'mediaPath' => "chat/1/abc-{$i}.pdf"]]);
        }
        Cache::put('openai:circuit', 1, 600);

        $found = app(RetrievalSearch::class)->search($bob, 'abc');

        $this->assertSame(
            [(string) Message::query()->where('type', MessageType::TEXT)->value('id')],
            array_column($found['results'], 'messageId'),
        );
        config(['gocha.ai_retrieval.search.keyword_pages' => 1]);
        $this->assertSame([], app(RetrievalSearch::class)->search($bob, 'abc')['results']);
    }

    public function test_hidden_vector_hits_do_not_starve_the_result(): void
    {
        [$alice, $bob, $conversationId] = $this->chat();
        foreach (range(1, 6) as $i) {
            $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        }
        app(AiPipeline::class)->process($conversationId);
        $ids = Message::query()->where('conversation_id', $conversationId)->orderBy('id')->pluck('id')->all();
        // Equal scores rank the newest first: Bob deleted the five newest for himself.
        foreach (array_slice($ids, 1) as $id) {
            MessageHide::query()->create(['message_id' => $id, 'user_id' => $bob->id]);
        }

        // "bill" is not in the text (no keyword match); the fake maps it to "invoice".
        $found = app(RetrievalSearch::class)->search($bob, 'bill', ['limit' => 1]);

        $this->assertSame(RetrievalSearch::HYBRID, $found['mode']);
        $this->assertSame([(string) $ids[0]], array_column($found['results'], 'messageId'));
        $this->assertSame(['semantic'], $found['results'][0]['matched']);
    }

    public function test_a_type_filter_is_applied_by_the_store_before_its_candidate_limit(): void
    {
        [$alice, , $conversationId] = $this->chat();
        $file = Message::query()->create(['conversation_id' => $conversationId, 'sender_user_id' => $alice->id, 'type' => MessageType::FILE, 'body' => '', 'metadata' => ['fileName' => 'lease-agreement-2026.pdf']]);
        foreach (['The invoice for the kitchen is attached', 'We should book the train tickets to Lisbon', 'Dinner on Friday at the new place?'] as $text) {
            $this->sendAiText($alice, $conversationId, $text);
        }
        app(AiPipeline::class)->process($conversationId);
        $vector = VectorMath::normalize($this->vectorFor('lease agreement'));

        // Two candidates, newest first: without the filter only text chunks are scored.
        $hits = app(VectorStore::class)->nearest($vector, new VectorQuery([$conversationId], 'text-embedding-3-small', self::DIMENSIONS, 5, 2, types: [MessageType::FILE]));
        $this->assertSame([(int) $file->id], array_map(fn ($hit) => $hit->messageId, $hits));
        $this->assertSame(['body', 'file_name'], RetrievalSources::sourcesFor([MessageType::FILE]));
        $this->assertSame([], app(VectorStore::class)->nearest($vector, new VectorQuery([$conversationId], 'text-embedding-3-small', self::DIMENSIONS, 5, 2, types: [MessageType::VOICE])));
        $this->assertSame(['body'], RetrievalSources::sourcesFor([MessageType::TEXT]));
        $this->assertSame(['body', 'transcript'], RetrievalSources::sourcesFor([MessageType::VOICE]));
    }

    public function test_history_is_walked_by_sequence_and_a_window_with_nothing_to_embed_queues_no_follow_up(): void
    {
        config(['gocha.ai_retrieval.index.scan_messages' => 2, 'gocha.ai_retrieval.index.max_empty_windows' => 2]);
        [$alice, , $conversationId] = $this->chat();
        foreach (range(1, 6) as $i) {
            Message::query()->create(['conversation_id' => $conversationId, 'sender_user_id' => $alice->id, 'type' => MessageType::CALL, 'body' => 'A call log entry that is long enough']);
        }
        $this->sendAiText($alice, $conversationId, 'The invoice for the kitchen is attached');
        $first = (int) Message::query()->where('conversation_id', $conversationId)->min('sequence');
        $last = (int) Message::query()->where('conversation_id', $conversationId)->max('sequence');
        $cursor = fn () => (int) DB::table('ai_retrieval_cursors')->where('conversation_id', $conversationId)->value('last_sequence');

        // Two windows of calls: no call to the model, the cursor moved on, no follow-up.
        $run = $this->pipelineRun($conversationId);
        app(RetrievalIndexer::class)->indexConversation($run);
        $this->assertSame($first + 3, $cursor());
        $this->assertTrue($run->unfinished());
        $this->assertFalse($run->wantsFollowUp());
        Http::assertNothingSent();

        // The next job goes on from there and reaches the text.
        $run = $this->pipelineRun($conversationId);
        app(RetrievalIndexer::class)->indexConversation($run);
        $this->assertSame($last, $cursor());
        $this->assertDatabaseCount('ai_retrieval_chunks', 1);
        $this->assertFalse($run->unfinished());
    }

    public function test_a_window_with_work_ends_the_job_and_asks_for_a_follow_up(): void
    {
        config(['gocha.ai_retrieval.index.scan_messages' => 2]);
        [$alice, , $conversationId] = $this->chat();
        foreach (['The invoice for the kitchen is attached', 'We should book the train tickets to Lisbon', 'Remember the automobile papers for the garage', 'Dinner on Friday at the new place?'] as $text) {
            $this->sendAiText($alice, $conversationId, $text);
        }
        $first = (int) Message::query()->where('conversation_id', $conversationId)->min('sequence');

        $run = $this->pipelineRun($conversationId);
        app(RetrievalIndexer::class)->indexConversation($run);

        $this->assertDatabaseCount('ai_retrieval_chunks', 2);
        $this->assertSame($first + 1, (int) DB::table('ai_retrieval_cursors')->where('conversation_id', $conversationId)->value('last_sequence'));
        $this->assertTrue($run->wantsFollowUp());
    }

    // ---------------------------------------------------------- the stores

    public function test_vectors_survive_packing_and_the_store_is_chosen_from_the_server_version(): void
    {
        $vector = VectorMath::normalize([3.0, 4.0, 0.0]);
        $this->assertEqualsWithDelta([0.6, 0.8, 0.0], VectorMath::unpack(VectorMath::pack($vector)), 1e-6);
        $this->assertSame(12, strlen(VectorMath::pack($vector)));

        $this->assertFalse(VectorStoreFactory::nativeVectors(null));
        $this->assertFalse(VectorStoreFactory::nativeVectors('10.11.6-MariaDB-0+deb12u1'));
        $this->assertFalse(VectorStoreFactory::nativeVectors('11.4.5-MariaDB-ubu2404'));
        $this->assertFalse(VectorStoreFactory::nativeVectors('8.0.36'));
        $this->assertFalse(VectorStoreFactory::nativeVectors('9.1.0'));
        $this->assertTrue(VectorStoreFactory::nativeVectors('11.7.2-MariaDB'));
        $this->assertTrue(VectorStoreFactory::nativeVectors('11.8.10-MariaDB-ubu2404'));
        $this->assertTrue(VectorStoreFactory::nativeVectors('5.5.5-12.0.2-MariaDB-log'));

        // Asked for on a server without vector functions: the blob store, not an error.
        config(['gocha.ai_retrieval.store' => 'mariadb_vector']);
        Cache::forget('ai:retrieval:native_vectors');
        $expected = VectorStoreFactory::nativeVectors(VectorStoreFactory::serverVersion()) ? MariaDbVectorStore::class : BlobVectorStore::class;
        $this->assertInstanceOf($expected, VectorStoreFactory::make());
    }

    /**
     * Runs on MariaDB 11.7+ only (not in CI, which has 10.11): the database
     * must rank the same rows as the PHP scorer, from the same bytes.
     */
    public function test_the_mariadb_vector_store_agrees_with_the_blob_store(): void
    {
        if (! VectorStoreFactory::nativeVectors(VectorStoreFactory::serverVersion())) {
            $this->markTestSkipped('Needs MariaDB 11.7 or newer.');
        }

        [$alice, $bob, $conversationId] = $this->chat();
        foreach (['The invoice for the kitchen is attached', 'We should book the train tickets to Lisbon', 'Remember the automobile papers for the garage', 'Dinner on Friday at the new place?'] as $text) {
            $this->sendAiText($alice, $conversationId, $text);
        }
        app(AiPipeline::class)->process($conversationId);

        $vector = VectorMath::normalize($this->vectorFor('car papers garage'));
        $query = new VectorQuery([$conversationId], 'text-embedding-3-small', self::DIMENSIONS, 3, 100);
        $blob = (new BlobVectorStore)->nearest($vector, $query);
        $native = (new MariaDbVectorStore)->nearest($vector, $query);

        $this->assertSame(array_map(fn ($hit) => $hit->messageId, $blob), array_map(fn ($hit) => $hit->messageId, $native));
        foreach ($blob as $i => $hit) {
            $this->assertEqualsWithDelta($hit->score, $native[$i]->score, 1e-4);
        }
        $this->assertSame([], (new MariaDbVectorStore)->nearest($vector, new VectorQuery([$conversationId + 999], 'text-embedding-3-small', self::DIMENSIONS, 3, 100)));

        config(['gocha.ai_retrieval.store' => 'mariadb_vector']);
        Cache::forget('ai:retrieval:native_vectors');
        $this->assertSame('mariadb_vector', app(VectorStore::class)->name());
        $found = app(RetrievalSearch::class)->search($bob, 'car papers garage');
        $this->assertContains('semantic', $found['results'][0]['matched']);
        $this->assertStringContainsString('automobile papers', $found['results'][0]['snippet']);
    }

    // ------------------------------------------------------------- helpers

    /** @return array{0: User, 1: User, 2: int} two people on the always-on wording and their chat */
    private function chat(): array
    {
        $alice = User::factory()->aiAlwaysOn()->create();
        $bob = User::factory()->aiAlwaysOn()->create();

        return [$alice, $bob, $this->startAiConversation($alice, $bob)];
    }

    private function pipelineRun(int $conversationId): AiPipelineRun
    {
        return new AiPipelineRun(Conversation::query()->findOrFail($conversationId), 'test-'.$conversationId, 12, microtime(true) + 50);
    }

    private function spendDailyBudget(User $user): void
    {
        DB::table('ai_budget_counters')->insert([
            'scope' => 'user:'.$user->id,
            'period' => now()->utc()->format('Y-m-d'),
            'spent_micros' => (int) config('gocha.ai_pipeline.budgets.user_daily_micros'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function notBefore(int $messageId): ?string
    {
        $value = DB::table('ai_retrieval_dirty')->where('message_id', $messageId)->value('not_before');

        return $value === null ? null : Carbon::parse($value)->format('Y-m-d H:i:s');
    }

    private function fakeEmbeddings(): void
    {
        Http::fake(['https://api.openai.com/v1/embeddings' => fn (Request $request) => $this->embeddingResponse($request)]);
    }

    private function embeddingResponse(Request $request)
    {
        $inputs = (array) $request->data()['input'];
        $data = [];
        $tokens = 0;
        foreach (array_values($inputs) as $index => $input) {
            $data[] = ['object' => 'embedding', 'index' => $index, 'embedding' => $this->vectorFor((string) $input)];
            $tokens += max(1, intdiv(strlen((string) $input), 4));
        }

        return Http::response(['object' => 'list', 'data' => $data, 'model' => $request->data()['model'], 'usage' => ['prompt_tokens' => $tokens, 'total_tokens' => $tokens]], 200);
    }

    /**
     * A deterministic stand-in for an embedding: each word adds to one
     * dimension, and a few synonyms share a word. Not normalized, as a real
     * provider's answer need not be.
     *
     * @return list<float>
     */
    private function vectorFor(string $text): array
    {
        $synonyms = ['car' => 'automobile', 'cars' => 'automobile', 'bill' => 'invoice'];
        $vector = array_fill(0, self::DIMENSIONS, 0.0);
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word) < 3) {
                continue;
            }
            $word = $synonyms[$word] ?? $word;
            $vector[crc32($word) % self::DIMENSIONS] += 1.0;
        }
        // Never all zeros.
        $vector[0] += 0.01;

        return $vector;
    }

    /** @return list<string> every text sent to the embeddings endpoint so far */
    private function embeddingInputs(): array
    {
        $inputs = [];
        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), '/embeddings')) {
                foreach ((array) $request->data()['input'] as $input) {
                    $inputs[] = (string) $input;
                }
            }
        }

        return $inputs;
    }
}
