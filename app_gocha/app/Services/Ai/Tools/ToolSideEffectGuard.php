<?php

namespace App\Services\Ai\Tools;

use Closure;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use WeakMap;

/**
 * Stops a tool from changing anything while it runs (4-04). Inside run():
 *
 * - a database statement that is not a read is refused before it executes,
 *   unless it writes to one of the bookkeeping tables (the AI usage ledger
 *   and budget counters, the cache), which a paid lookup needs;
 * - a queued job, an email, a notification and a broadcast event are refused
 *   before they go out;
 * - an HTTP request is refused unless its host is on the short allow-list
 *   (the model provider, for embeddings).
 *
 * This is the check behind "no tool can execute a side effect". It does not
 * see file writes or a tool that opens its own socket; code review and each
 * tool's own test (run through ToolRegistry) cover those.
 */
final class ToolSideEffectGuard
{
    private static int $depth = 0;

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

        $outer = [self::$tables, self::$hosts, self::$tripped];
        self::$tables = array_map('strtolower', array_values(array_filter((array) config('gocha.ai.tools.bookkeeping_tables', []), 'is_string')));
        self::$hosts = array_map('strtolower', array_values(array_filter((array) config('gocha.ai.tools.allowed_hosts', []), 'is_string')));
        self::$tripped = null;
        self::$depth++;

        try {
            $result = $work();
            if (self::$tripped !== null) {
                throw new ToolSideEffectException(self::$tripped);
            }

            return $result;
        } finally {
            self::$depth--;
            [self::$tables, self::$hosts, self::$tripped] = $outer;
        }
    }

    public static function active(): bool
    {
        return self::$depth > 0;
    }

    private static function hook(): void
    {
        self::$hooked ??= new WeakMap();

        $connections = DB::getConnections();
        $connections[] = DB::connection();
        foreach ($connections as $connection) {
            if ($connection instanceof Connection && ! isset(self::$hooked[$connection])) {
                self::$hooked[$connection] = true;
                $connection->beforeExecuting(static function (string $sql): void {
                    if (self::$depth > 0 && ! self::statementAllowed($sql)) {
                        self::refuse('database_write');
                    }
                });
            }
        }

        // With Event::fake() this is the fake, which hands listeners on to the real dispatcher.
        $events = Event::getFacadeRoot();
        if ($events instanceof Dispatcher && ! isset(self::$hooked[$events])) {
            self::$hooked[$events] = true;
            $events->listen('*', static function (string $name, array $payload): void {
                if (self::$depth > 0) {
                    self::inspectEvent($payload[0] ?? null);
                }
            });
        }
    }

    private static function inspectEvent(mixed $event): void
    {
        match (true) {
            $event instanceof JobQueueing => self::refuse('queued_job'),
            $event instanceof MessageSending => self::refuse('mail'),
            $event instanceof NotificationSending => self::refuse('notification'),
            $event instanceof ShouldBroadcast => self::refuse('broadcast'),
            $event instanceof RequestSending => in_array(strtolower((string) parse_url($event->request->url(), PHP_URL_HOST)), self::$hosts, true)
                ? null
                : self::refuse('http_request'),
            default => null,
        };
    }

    /**
     * Reads pass. A write passes only when its table is a bookkeeping table.
     */
    private static function statementAllowed(string $sql): bool
    {
        $sql = ltrim(preg_replace('~/\*.*?\*/~s', ' ', $sql) ?? $sql, " \t\n\r(");
        if (preg_match('/^(select|show|explain|describe|desc|values)\b/i', $sql) === 1) {
            return true;
        }
        if (preg_match('/^pragma\b[^=]*$/i', $sql) === 1) {
            return true;
        }
        if (preg_match('/^with\b/i', $sql) === 1) {
            return preg_match('/\b(insert|update|delete|replace|merge)\b/i', $sql) !== 1;
        }
        if (preg_match('/^(?:insert\s+(?:or\s+\w+\s+)?(?:ignore\s+)?into|replace\s+into|update(?:\s+or\s+\w+)?|delete\s+from)\s+[`"\[]?([A-Za-z0-9_]+)[`"\]]?/i', $sql, $match) === 1) {
            return in_array(strtolower($match[1]), self::$tables, true);
        }

        return false;
    }

    private static function refuse(string $kind): never
    {
        self::$tripped ??= $kind;

        throw new ToolSideEffectException($kind);
    }
}
