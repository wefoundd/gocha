<?php

namespace App\Services\Ai\Tools;

use Closure;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use WeakMap;

/**
 * Stops a tool from changing anything while it runs (4-04,
 * docs/design/ai-prompt-safety.md section 3). Inside run():
 *
 * - a database statement that is not a read is refused before it executes,
 *   on every connection, also one first opened inside the tool. So is a
 *   statement with a second statement after a ";" (DB::unprepared);
 * - AiGate's own bookkeeping (the AI usage ledger, the budget counters, the
 *   breaker's cache) runs through bookkeeping(), which allows writes to those
 *   tables only, in the plain shapes the gate uses: `update <t> set`,
 *   `insert into <t> (`, `delete from <t> where`. A tool's own writes to
 *   them are refused;
 * - a queued job (also one the sync queue runs at once), an email, a
 *   notification and a broadcast event are refused before they go out;
 * - an HTTP request is refused unless its host is on the short allow-list
 *   (the model provider, for embeddings).
 *
 * What it cannot see (section 8 of the design doc): file, storage and
 * file-cache writes, processes, sockets, raw PDO calls (`getPdo()->exec()`),
 * a ShouldBroadcastNow event (broadcast before any listener runs), work
 * deferred past the request (`afterResponse`, `defer`), a job run with
 * dispatch_sync or a handler that is not queued, and side-effecting SQL
 * functions inside a SELECT. Code review and each tool's own test (run
 * through ToolRegistry) cover those. ToolRegistry refuses to run a tool inside
 * an open transaction, where afterCommit work would wait until after the
 * guard has ended.
 */
final class ToolSideEffectGuard
{
    /** What bookkeeping() may write. */
    private const BOOKKEEPING_TABLES = ['ai_usage_ledger', 'ai_budget_counters', 'cache', 'cache_locks'];

    private static int $depth = 0;

    private static int $bookkeeping = 0;

    private static ?string $tripped = null;

    /** @var list<string> */
    private static array $tables = [];

    /** @var list<string> */
    private static array $hosts = [];

    /** @var WeakMap<object, true>|null */
    private static ?WeakMap $hooked = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws ToolSideEffectException when the work tried to change something, also when it caught the refusal itself
     */
    public static function run(Closure $work): mixed
    {
        self::hook();

        $outer = [self::$tables, self::$hosts, self::$tripped, self::$bookkeeping];
        self::$tables = array_map('strtolower', array_values(array_filter((array) config('gocha.ai.tools.bookkeeping_tables', []), 'is_string')));
        self::$hosts = array_map('strtolower', array_values(array_filter((array) config('gocha.ai.tools.allowed_hosts', []), 'is_string')));
        self::$tripped = null;
        self::$bookkeeping = 0;
        self::$depth++;

        try {
            $result = $work();
            if (self::$tripped !== null) {
                throw new ToolSideEffectException(self::$tripped);
            }

            return $result;
        } finally {
            self::$depth--;
            [self::$tables, self::$hosts, self::$tripped, self::$bookkeeping] = $outer;
        }
    }

    /**
     * AiGate's and the breaker's own writes while a tool may be running (a
     * paid lookup inside a tool). Only those tables, in the plain shapes they
     * use, and nothing else: mail, jobs and outside calls stay refused. Only
     * AiGate and AiCircuitBreaker call this (AiPromptArchitectureTest).
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function bookkeeping(Closure $work): mixed
    {
        if (self::$depth === 0) {
            return $work();
        }

        self::$bookkeeping++;
        try {
            return $work();
        } finally {
            self::$bookkeeping--;
        }
    }

    public static function active(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Whether a transaction is open whose afterCommit callbacks (events, jobs,
     * mail dispatched "after commit") would run only after it commits, which
     * may be after the guard has ended. The wrapping transaction of a test
     * does not count: Laravel runs those callbacks at once.
     */
    public static function insideTransaction(): bool
    {
        $manager = app()->bound('db.transactions') ? app('db.transactions') : null;
        if ($manager instanceof DatabaseTransactionsManager) {
            return $manager->callbackApplicableTransactions()->isNotEmpty();
        }

        return DB::transactionLevel() > 0;
    }

    private static function hook(): void
    {
        self::$hooked ??= new WeakMap();

        $connections = DB::getConnections();
        $connections[] = DB::connection();
        foreach ($connections as $connection) {
            if ($connection instanceof Connection) {
                self::hookConnection($connection);
            }
        }

        // With Event::fake() this is the fake, which hands listeners on to the real dispatcher.
        $events = Event::getFacadeRoot();
        if ($events instanceof Dispatcher && ! isset(self::$hooked[$events])) {
            self::$hooked[$events] = true;
            $events->listen('*', static function (string $_name, array $payload): void {
                $event = $payload[0] ?? null;
                // A connection opened later, also inside a tool, is hooked before its first query.
                if ($event instanceof ConnectionEstablished) {
                    self::hookConnection($event->connection);

                    return;
                }
                if (self::$depth > 0) {
                    self::inspectEvent($event);
                }
            });
        }
    }

    private static function hookConnection(Connection $connection): void
    {
        self::$hooked ??= new WeakMap();
        if (isset(self::$hooked[$connection])) {
            return;
        }
        self::$hooked[$connection] = true;
        $connection->beforeExecuting(static function (string $sql): void {
            if (self::$depth > 0 && ! self::statementAllowed($sql)) {
                self::refuse('database_write');
            }
        });
    }

    private static function inspectEvent(mixed $event): void
    {
        match (true) {
            $event instanceof JobQueueing => self::refuse('queued_job'),
            // The sync queue (production) runs the job at once, without JobQueueing.
            $event instanceof JobProcessing => self::refuse('queued_job'),
            $event instanceof MessageSending => self::refuse('mail'),
            $event instanceof NotificationSending => self::refuse('notification'),
            $event instanceof ShouldBroadcast => self::refuse('broadcast'),
            $event instanceof RequestSending => in_array(strtolower((string) parse_url($event->request->url(), PHP_URL_HOST)), self::$hosts, true)
                ? null
                : self::refuse('http_request'),
            // Backstop: a statement ran on a connection that was never hooked (made
            // outside the database manager). Too late to stop, but the tool is refused.
            $event instanceof QueryExecuted => ! isset(self::$hooked[$event->connection]) && ! self::statementAllowed($event->sql)
                ? self::refuse('database_write')
                : null,
            default => null,
        };
    }

    /**
     * Reads pass. A write passes only inside bookkeeping() for its tables, or
     * for a table listed in `gocha.ai.tools.bookkeeping_tables`, and only in
     * the plain single-table shapes. More than one statement never passes.
     */
    private static function statementAllowed(string $sql): bool
    {
        // A ";" with anything after it, anywhere (also in a literal or a comment, which
        // cannot be told apart without parsing): refused. Queries use bindings.
        if (preg_match('/;\s*\S/', $sql) === 1) {
            return false;
        }
        $sql = ltrim(preg_replace('~/\*.*?\*/~s', ' ', $sql) ?? $sql, " \t\n\r(");

        if (preg_match('/^(select|show|explain|describe|desc|values)\b/i', $sql) === 1) {
            // MySQL can write a file from a SELECT.
            return preg_match('/\binto\s+(outfile|dumpfile)\b/i', $sql) !== 1;
        }
        if (preg_match('/^pragma\b[^=]*$/i', $sql) === 1) {
            return true;
        }
        if (preg_match('/^with\b/i', $sql) === 1) {
            return preg_match('/\b(insert|update|delete|replace|merge)\b/i', $sql) !== 1;
        }

        $tables = self::$bookkeeping > 0 ? [...self::BOOKKEEPING_TABLES, ...self::$tables] : self::$tables;
        if ($tables === []) {
            return false;
        }
        $table = '[`"\[]?([A-Za-z0-9_]+)[`"\]]?';
        $shapes = [
            '/^insert\s+(?:or\s+\w+\s+)?(?:ignore\s+)?into\s+'.$table.'\s*\(/i',
            '/^replace\s+into\s+'.$table.'\s*\(/i',
            '/^update\s+(?:or\s+\w+\s+)?'.$table.'\s+set\s/i',
            '/^delete\s+from\s+'.$table.'\s+where\s/i',
        ];
        foreach ($shapes as $shape) {
            if (preg_match($shape, $sql, $match) === 1) {
                return in_array(strtolower($match[1]), $tables, true);
            }
        }

        return false;
    }

    private static function refuse(string $kind): never
    {
        self::$tripped ??= $kind;

        throw new ToolSideEffectException($kind);
    }
}
