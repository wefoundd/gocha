<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\SuggestedReply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * 4-07 suggested replies under real concurrency (PR #125 review): storing a
 * suggestion (conversation, users, message: docs/design/orders.md section 5)
 * against a delete for everyone in the same chat. Two PHP processes with
 * their own connections; the interleaving is forced, not left to timing.
 * SQLite has no row locks, so the test is skipped there.
 *
 * Run: DB_CONNECTION=mysql DB_DATABASE=<empty test db> php artisan test --filter=SuggestedRepliesConcurrencyTest
 * The database is wiped (migrate:fresh). CI runs it on MariaDB, serially on a
 * server nothing else uses: InnoDB's deadlock counter is server-wide.
 */
class SuggestedRepliesConcurrencyTest extends TestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs MySQL or MariaDB: SQLite has no row locks.');
        }

        if (! self::$migrated) {
            Artisan::call('migrate:fresh');
            self::$migrated = true;
        }
    }

    public static function tearDownAfterClass(): void
    {
        // The workers' rows are committed: make the next RefreshDatabase test migrate afresh.
        if (self::$migrated) {
            RefreshDatabaseState::$migrated = false;
            self::$migrated = false;
        }

        parent::tearDownAfterClass();
    }

    public function test_storing_a_suggestion_while_another_message_is_deleted_for_everyone_does_not_deadlock(): void
    {
        $deadlocks = $this->deadlocks();
        if ($deadlocks === null) {
            $this->markTestSkipped('This server shows no Innodb_deadlocks status (MariaDB).');
        }

        [$alice, $bob] = User::factory()->aiAlwaysOn()->count(2)->create()->all();
        $chat = Conversation::query()->create(['type' => 'dm', 'created_by_user_id' => $alice->id]);
        foreach ([$alice, $bob] as $member) {
            ConversationParticipant::query()->create(['conversation_id' => $chat->id, 'user_id' => $member->id]);
        }
        $asked = Message::query()->create(['conversation_id' => $chat->id, 'sender_user_id' => $bob->id, 'type' => 'text', 'body' => 'Can you call the bank?']);
        $typo = Message::query()->create(['conversation_id' => $chat->id, 'sender_user_id' => $bob->id, 'type' => 'text', 'body' => 'Sorry, wrong chat.']);

        // This process holds Alice's user row. The store takes the conversation (shared)
        // and waits for it; the deletion then starts and must wait for the conversation
        // too. Had it locked its message first (the old order), letting go would make the
        // store wait for that message while the deletion waits for the conversation: a
        // deadlock InnoDB breaks by killing one of them.
        $processes = [];
        DB::beginTransaction();
        try {
            User::query()->whereKey($alice->id)->lockForUpdate()->first();
            $processes[] = $this->startWorker([
                'action' => 'store', 'readerId' => $alice->id, 'conversationId' => $chat->id,
                'questionId' => $typo->id, 'people' => [$bob->id, $alice->id],
            ]);
            $this->waitForLockWaits(1);
            $processes[] = $this->startWorker([
                'action' => 'delete-for-everyone', 'conversationId' => $chat->id, 'messageId' => $typo->id, 'userId' => $bob->id,
            ]);
            $this->waitForLockWaits(2);
        } finally {
            DB::commit();
        }
        [$store, $delete] = $this->results($processes);

        // The store went first and kept its row; the deletion came after it and deleted it.
        $this->assertSame(['ok' => true, 'stored' => true], $store);
        $this->assertSame(['ok' => true, 'deleted' => true], $delete);
        $this->assertNotNull(Message::query()->findOrFail($typo->id)->deleted_at);
        $this->assertSame(0, SuggestedReply::query()->where('conversation_id', $chat->id)->count());
        $this->assertSame($deadlocks, $this->deadlocks(), 'InnoDB detected a deadlock.');
        $this->assertNotNull($asked);
    }

    /** @param  array<string, mixed>  $job */
    private function startWorker(array $job): Process
    {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/suggested_replies_worker.php'), json_encode($job)],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => config('database.default'),
                'DB_DATABASE' => DB::connection()->getDatabaseName(),
                'CACHE_DRIVER' => 'array',
                'QUEUE_CONNECTION' => 'sync',
            ],
        );
        $process->setTimeout(60);
        $process->start();

        return $process;
    }

    /**
     * @param  list<Process>  $processes
     * @return list<array<string, mixed>>
     */
    private function results(array $processes): array
    {
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $result = json_decode($process->getOutput(), true);
            $this->assertIsArray($result, 'Worker failed: '.$process->getOutput().$process->getErrorOutput());
            $results[] = $result;
        }

        return $results;
    }

    /** Block until `$count` transactions wait for a row lock (InnoDB refreshes innodb_trx at most every 0.1 s). */
    private function waitForLockWaits(int $count): void
    {
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            usleep(250_000);
            $waiting = (int) DB::selectOne("select count(*) as n from information_schema.innodb_trx where trx_state = 'LOCK WAIT'")->n;
            if ($waiting >= $count) {
                return;
            }
        }

        $this->fail('Expected '.$count.' transactions waiting for a lock: '.json_encode(DB::select('show full processlist')));
    }

    private function deadlocks(): ?int
    {
        $row = DB::selectOne("show global status like 'Innodb_deadlocks'");

        return $row ? (int) $row->Value : null;
    }
}
