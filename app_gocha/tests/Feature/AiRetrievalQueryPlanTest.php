<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ai\Retrieval\RetrievalSearch;
use App\Services\Ai\Retrieval\Stores\BlobVectorStore;
use App\Services\Ai\Retrieval\VectorMath;
use App\Services\Ai\Retrieval\VectorQuery;
use App\Support\ConversationType;
use App\Support\MessageType;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * Query plans of the retrieval search on MariaDB (PR #114 review, H1 and M1;
 * docs/design/ai-retrieval.md section 6). Skipped on SQLite, run by the
 * MariaDB CI job. The real queries are captured while they run and then
 * EXPLAINed on a table with other people's conversations in it, so a plan
 * that walks the whole table instead of the asker's index range fails here.
 */
class AiRetrievalQueryPlanTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    private const DIMENSIONS = 64;

    private const CONVERSATIONS = 300;

    private const MESSAGES_PER_CONVERSATION = 100;

    /** The asker's own conversations: the first ones, so the newest ids belong to others. */
    private const ASKER_CONVERSATIONS = 3;

    private User $asker;

    /** @var list<int> */
    private array $askerConversations = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Query plans are checked on MariaDB (the CI job), not SQLite.');
        }

        $this->enableAiPipeline();
        config([
            'gocha.ai_retrieval.enabled' => true,
            'gocha.ai_retrieval.store' => 'blob',
            'gocha.ai_retrieval.dimensions' => self::DIMENSIONS,
            'gocha.ai.consent.required_version' => 2,
        ]);
        $this->seedChats();
        Http::fake(['https://api.openai.com/v1/embeddings' => Http::response([
            'object' => 'list',
            'data' => [['object' => 'embedding', 'index' => 0, 'embedding' => array_fill(0, self::DIMENSIONS, 0.125)]],
            'model' => 'text-embedding-3-small',
            'usage' => ['prompt_tokens' => 4, 'total_tokens' => 4],
        ], 200)]);
    }

    public function test_both_halves_read_messages_through_the_askers_index_range_not_the_whole_table(): void
    {
        $queries = $this->capture(fn () => $this->assertSame(RetrievalSearch::HYBRID, app(RetrievalSearch::class)->search($this->asker, 'invoice kitchen')['mode']));

        // Keyword half.
        $keyword = $this->single($queries, fn (QueryExecuted $query) => str_contains($query->sql, 'from `messages`') && str_contains($query->sql, 'LIKE'));
        $plan = $this->explain($keyword);
        $messages = $this->rowFor($plan, 'messages');
        $this->assertSame('messages_conversation_id_created_at_index', $messages->key, $this->describe($plan));
        $this->assertContains($messages->type, ['range', 'ref'], $this->describe($plan));
        $this->assertLessThan(self::CONVERSATIONS * self::MESSAGES_PER_CONVERSATION / 10, (int) $messages->rows, $this->describe($plan));
        // `messages` is read first and each sender's consent is one primary-key lookup,
        // not a walk from `users` into every message of every consenting person.
        $this->assertSame('messages', $plan[0]->table, $this->describe($plan));
        $users = $this->rowFor($plan, 'users');
        $this->assertSame('PRIMARY', $users->key, $this->describe($plan));
        $this->assertSame('eq_ref', $users->type, $this->describe($plan));

        // The vector hits, loaded again from `messages`.
        $hits = $this->single($queries, fn (QueryExecuted $query) => str_contains($query->sql, 'from `messages`') && ! str_contains($query->sql, 'LIKE') && preg_match('/and `id` in \(/', $query->sql) === 1);
        $plan = $this->explain($hits);
        $messages = $this->rowFor($plan, 'messages');
        $this->assertSame('messages', $plan[0]->table, $this->describe($plan));
        $this->assertContains($messages->type, ['range', 'ref', 'eq_ref'], $this->describe($plan));
        $this->assertLessThan(self::CONVERSATIONS * self::MESSAGES_PER_CONVERSATION / 10, (int) $messages->rows, $this->describe($plan));
    }

    public function test_the_blob_candidates_are_chosen_from_the_index_alone_and_blobs_are_read_by_primary_key(): void
    {
        $store = new BlobVectorStore;
        $vector = VectorMath::normalize(array_map(fn ($i) => (float) (($i * 7) % 11) + 0.5, range(1, self::DIMENSIONS)));

        foreach ([
            'plain' => new VectorQuery($this->askerConversations, 'text-embedding-3-small', self::DIMENSIONS, 40, 2000),
            'every filter' => new VectorQuery($this->askerConversations, 'text-embedding-3-small', self::DIMENSIONS, 40, 2000, [999_999], (int) $this->asker->id, now()->subYear(), now(), ['body', 'file_name'], [MessageType::TEXT, MessageType::FILE]),
        ] as $label => $query) {
            $queries = $this->capture(fn () => $store->nearest($vector, $query));

            $candidates = $this->single($queries, fn (QueryExecuted $q) => str_starts_with($q->sql, 'select `id` from `ai_retrieval_chunks`'));
            $plan = $this->explain($candidates);
            $row = $this->rowFor($plan, 'ai_retrieval_chunks');
            $this->assertSame('ai_retrieval_chunks_candidates_index', $row->key, $label.': '.$this->describe($plan));
            $this->assertContains($row->type, ['range', 'ref'], $label.': '.$this->describe($plan));
            // Covering: no table row (and so no blob) is read to choose the candidates.
            $this->assertStringContainsString('Using index', (string) $row->Extra, $label.': '.$this->describe($plan));
            $this->assertStringNotContainsString('Using index condition', (string) $row->Extra, $label.': '.$this->describe($plan));

            $load = collect($queries)->first(fn (QueryExecuted $q) => str_contains($q->sql, '`embedding`') && str_contains($q->sql, 'from `ai_retrieval_chunks`'));
            if ($load !== null) {
                $loadRow = $this->rowFor($this->explain($load), 'ai_retrieval_chunks');
                $this->assertSame('PRIMARY', $loadRow->key, $label);
            }
        }
    }

    // ------------------------------------------------------------- helpers

    /**
     * Other people's chats, many of them and newer than the asker's, and the
     * asker's own few. Bulk inserts: about 30 000 messages and 6 000 chunks.
     */
    private function seedChats(): void
    {
        $this->asker = User::factory()->aiAlwaysOn()->create();
        $others = User::factory()->count(12)->aiAlwaysOn()->create()->modelKeys();
        $now = now()->startOfSecond();

        $conversationRows = [];
        for ($c = 0; $c < self::CONVERSATIONS; $c++) {
            $conversationRows[] = ['type' => ConversationType::DM, 'message_sequence' => self::MESSAGES_PER_CONVERSATION, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($conversationRows, 500) as $rows) {
            DB::table('conversations')->insert($rows);
        }
        $conversationIds = DB::table('conversations')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->askerConversations = array_slice($conversationIds, 0, self::ASKER_CONVERSATIONS);

        $participants = [];
        foreach ($conversationIds as $index => $conversationId) {
            $other = $others[$index % count($others)];
            $first = in_array($conversationId, $this->askerConversations, true) ? (int) $this->asker->id : $others[($index + 1) % count($others)];
            foreach ([$first, $other] as $userId) {
                $participants[] = ['conversation_id' => $conversationId, 'user_id' => $userId, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($participants, 500) as $rows) {
            DB::table('conversation_participants')->insert($rows);
        }

        $words = ['invoice', 'kitchen', 'train', 'garden', 'dinner', 'lease', 'holiday', 'garage'];
        $messageRows = [];
        foreach ($conversationIds as $index => $conversationId) {
            $sender = in_array($conversationId, $this->askerConversations, true) ? (int) $this->asker->id : $others[$index % count($others)];
            for ($m = 1; $m <= self::MESSAGES_PER_CONVERSATION; $m++) {
                $at = $now->copy()->subMinutes((self::MESSAGES_PER_CONVERSATION - $m) * 60 + $index);
                $messageRows[] = [
                    'conversation_id' => $conversationId,
                    'sender_user_id' => $sender,
                    'type' => MessageType::TEXT,
                    'body' => 'A message about the '.$words[($m + $index) % count($words)].' number '.$m,
                    'sequence' => $m,
                    'created_at' => $at,
                    'updated_at' => $at,
                ];
            }
        }
        foreach (array_chunk($messageRows, 1000) as $rows) {
            DB::table('messages')->insert($rows);
        }

        // One chunk for every fifth message, as the indexer would store it.
        $chunkRows = [];
        $embedding = VectorMath::pack(array_fill(0, self::DIMENSIONS, 0.125));
        DB::table('messages')->whereRaw('MOD(id, 5) = 0')->orderBy('id')->select(['id', 'conversation_id', 'sender_user_id', 'created_at'])
            ->chunkById(1000, function ($messages) use (&$chunkRows, $embedding, $now) {
                foreach ($messages as $message) {
                    $chunkRows[] = [
                        'conversation_id' => $message->conversation_id,
                        'message_id' => $message->id,
                        'sender_id' => $message->sender_user_id,
                        'source' => 'body',
                        'message_type' => MessageType::TEXT,
                        'chunk_index' => 0,
                        'char_start' => 0,
                        'char_length' => 30,
                        'content_hash' => str_repeat('a', 64),
                        'model' => 'text-embedding-3-small',
                        'dimensions' => self::DIMENSIONS,
                        'embedding' => $embedding,
                        'message_created_at' => $message->created_at,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            });
        foreach (array_chunk($chunkRows, 1000) as $rows) {
            DB::table('ai_retrieval_chunks')->insert($rows);
        }
    }

    /** @return list<QueryExecuted> */
    private function capture(callable $run): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query;
        });
        $run();
        // DB::listen cannot be removed; later captures start a fresh list.
        $captured = $queries;
        $queries = [];

        return $captured;
    }

    /** @param  list<QueryExecuted>  $queries */
    private function single(array $queries, callable $match): QueryExecuted
    {
        $found = array_values(array_filter($queries, $match));
        $this->assertNotEmpty($found, 'The query was not run. Queries: '.implode("\n", array_map(fn ($q) => $q->sql, $queries)));

        return $found[0];
    }

    /** @return list<object> */
    private function explain(QueryExecuted $query): array
    {
        return DB::select('EXPLAIN '.$query->sql, $query->bindings);
    }

    /** @param  list<object>  $plan */
    private function rowFor(array $plan, string $table): object
    {
        foreach ($plan as $row) {
            if ($row->table === $table) {
                return $row;
            }
        }
        $this->fail("No plan row for {$table}: ".$this->describe($plan));
    }

    /** @param  list<object>  $plan */
    private function describe(array $plan): string
    {
        return json_encode($plan, JSON_PRETTY_PRINT) ?: '';
    }
}
