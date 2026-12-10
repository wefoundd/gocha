<?php

namespace App\Services\Chat;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-conversation message sequence (docs/design/realtime.md, section 4).
 *
 * Bound as a scoped singleton (AppServiceProvider): "columns are missing" is
 * remembered for the current request only.
 */
class MessageSequencer
{
    private bool $columnsMissing = false;

    /**
     * Take the next sequence for a conversation, or null while the columns do
     * not exist yet (new code is live but the migration has not run). Such a
     * message is stored without a number and numbered later by resequence().
     *
     * Must run inside the transaction that inserts the message (Message::save()
     * guarantees that). The UPDATE takes the conversation row lock until commit,
     * which serialises concurrent senders on MySQL/MariaDB.
     */
    public function next(int $conversationId): ?int
    {
        return $this->attempt(function () use ($conversationId) {
            DB::table('conversations')
                ->where('id', $conversationId)
                ->update(['message_sequence' => DB::raw('message_sequence + 1')]);

            return (int) DB::table('conversations')
                ->where('id', $conversationId)
                ->value('message_sequence');
        });
    }

    /**
     * The next sequence of several conversations in two queries, for a send that
     * writes one message into each of them. Same rules as next(); empty while the
     * columns do not exist yet.
     *
     * @param  list<int>  $conversationIds  distinct ids
     * @return array<int, int> conversation id => sequence
     */
    public function nextForMany(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return $this->attempt(function () use ($conversationIds) {
            DB::table('conversations')
                ->whereIn('id', $conversationIds)
                ->update(['message_sequence' => DB::raw('message_sequence + 1')]);

            return DB::table('conversations')
                ->whereIn('id', $conversationIds)
                ->pluck('message_sequence', 'id')
                ->map(fn ($sequence) => (int) $sequence)
                ->all();
        }, []);
    }

    /**
     * Run a query that needs the sequence columns. Returns $default instead of
     * failing when they do not exist yet, so reads keep working through a deploy.
     * The normal path pays nothing for this: the schema is only inspected after
     * a query has already failed.
     *
     * @template T
     *
     * @param  Closure(): T  $query
     * @param  T|null  $default
     * @return T|null
     */
    public function attempt(Closure $query, mixed $default = null): mixed
    {
        if ($this->columnsMissing) {
            return $default;
        }

        try {
            return $query();
        } catch (QueryException $e) {
            if ($this->columnsExist()) {
                throw $e;
            }

            $this->columnsMissing = true;

            return $default;
        }
    }

    /**
     * Asks the schema directly (two queries). For one-off callers such as the
     * repair command; request paths wrap their query in attempt() instead.
     */
    public function available(): bool
    {
        if ($this->columnsMissing) {
            return false;
        }

        if (! $this->columnsExist()) {
            $this->columnsMissing = true;
        }

        return ! $this->columnsMissing;
    }

    /**
     * Number every message that has no sequence yet, in every conversation.
     * Safe to run at any time and as often as needed.
     *
     * @return array{conversations: int, messages: int}
     */
    public function resequenceAll(): array
    {
        $conversationIds = DB::table('messages')
            ->whereNull('sequence')
            ->distinct()
            ->orderBy('conversation_id')
            ->pluck('conversation_id');

        $messages = 0;
        foreach ($conversationIds as $conversationId) {
            $messages += $this->resequence((int) $conversationId);
        }

        return ['conversations' => $conversationIds->count(), 'messages' => $messages];
    }

    /**
     * Give the unnumbered messages of one conversation their place in insert
     * (id) order.
     *
     * Everything from the first unnumbered message onwards is renumbered, so a
     * message that was sent, and numbered, while older rows were still waiting
     * ends up after them. Messages before that point keep their sequence. A
     * renumbered message only ever moves up, never down.
     *
     * @return int how many messages were numbered or renumbered
     */
    public function resequence(int $conversationId): int
    {
        return DB::transaction(function () use ($conversationId) {
            // Same lock a sender takes, so a message sent meanwhile waits here.
            $conversation = DB::table('conversations')->where('id', $conversationId)->lockForUpdate()->first();
            if (! $conversation) {
                return 0;
            }

            $messages = fn () => DB::table('messages')->where('conversation_id', $conversationId);

            $firstUnnumbered = $messages()->whereNull('sequence')->min('id');
            if ($firstUnnumbered === null) {
                $this->raiseCounter($conversationId, (int) $messages()->max('sequence'));

                return 0;
            }

            $next = (int) $messages()->where('id', '<', $firstUnnumbered)->max('sequence');
            $ids = $messages()->where('id', '>=', $firstUnnumbered)->orderBy('id')->pluck('id');

            // Cleared first so the unique index never sees two rows with one number.
            $messages()->where('id', '>=', $firstUnnumbered)->whereNotNull('sequence')->update(['sequence' => null]);

            foreach ($ids as $id) {
                $next++;
                DB::table('messages')->where('id', $id)->update(['sequence' => $next]);
            }

            $this->raiseCounter($conversationId, $next);

            return $ids->count();
        });
    }

    /** The counter never moves backwards. */
    private function raiseCounter(int $conversationId, int $to): void
    {
        DB::table('conversations')
            ->where('id', $conversationId)
            ->where('message_sequence', '<', $to)
            ->update(['message_sequence' => $to]);
    }

    private function columnsExist(): bool
    {
        return Schema::hasColumn('messages', 'sequence')
            && Schema::hasColumn('conversations', 'message_sequence');
    }
}
