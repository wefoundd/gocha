<?php

namespace App\Console\Commands;

use App\Services\Ai\Retrieval\VectorStore;
use App\Services\Ai\Retrieval\VectorStoreFactory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner tools for the retrieval index (4-03, docs/design/ai-retrieval.md).
 * None of them calls a model.
 *
 *   check    which database this is and which vector store fits it
 *   status   how much is indexed
 *   prune    remove chunks whose message was deleted for everyone
 *   reindex  make the indexer walk a conversation again from its first message
 */
class AiRetrievalCommand extends Command
{
    protected $signature = 'gocha:ai-retrieval {action : check, status, prune or reindex} {--conversation= : conversation id (reindex)}';

    protected $description = 'Retrieval index: check the database version, show status, prune or re-index.';

    /** Chunk ids looked at per prune step. */
    private const PRUNE_RANGE = 1000;

    public function handle(VectorStore $store): int
    {
        return match ((string) $this->argument('action')) {
            'check' => $this->check($store),
            'status' => $this->status($store),
            'prune' => $this->prune(),
            'reindex' => $this->reindex(),
            default => $this->unknown(),
        };
    }

    private function check(VectorStore $store): int
    {
        Cache::forget('ai:retrieval:native_vectors');
        $version = VectorStoreFactory::serverVersion();
        $native = VectorStoreFactory::nativeVectors($version);

        $this->line('driver='.DB::connection()->getDriverName());
        $this->line('version='.($version ?? 'unknown'));
        $this->line('native_vectors='.($native ? 'yes' : 'no'));
        $this->line('configured_store='.(string) config('gocha.ai_retrieval.store', 'blob'));
        $this->line('store_in_use='.VectorStoreFactory::make()->name());
        $this->line('recommended_store='.($native ? VectorStoreFactory::MARIADB_VECTOR : VectorStoreFactory::BLOB));
        if ($native && $store->name() !== VectorStoreFactory::MARIADB_VECTOR) {
            $this->line('Set GOCHA_AI_RETRIEVAL_STORE=mariadb_vector and run config:cache. No data has to move.');
        }

        return self::SUCCESS;
    }

    private function status(VectorStore $store): int
    {
        if (! Schema::hasTable('ai_retrieval_chunks')) {
            $this->line('ai_retrieval=not_migrated');

            return self::SUCCESS;
        }

        $this->line('enabled='.(config('gocha.ai_retrieval.enabled') ? 'true' : 'false'));
        $this->line('store='.$store->name());
        $this->line('chunks='.DB::table('ai_retrieval_chunks')->count());
        $this->line('messages='.DB::table('ai_retrieval_chunks')->distinct()->count('message_id'));
        $this->line('conversations='.DB::table('ai_retrieval_cursors')->count());
        $this->line('waiting='.DB::table('ai_retrieval_dirty')->count());

        return self::SUCCESS;
    }

    /**
     * A safety net: delete-for-everyone already removes chunks while the flag is on.
     *
     * Walks the chunk table in primary-key ranges of PRUNE_RANGE ids. Each step
     * reads one range through a join to `messages` and deletes what it found by
     * primary key, so no statement scans or locks the whole table.
     */
    private function prune(): int
    {
        if (! Schema::hasTable('ai_retrieval_chunks')) {
            $this->line('ai_retrieval_pruned=0');

            return self::SUCCESS;
        }

        $removed = 0;
        $from = (int) (DB::table('ai_retrieval_chunks')->min('id') ?? 0);
        $last = (int) (DB::table('ai_retrieval_chunks')->max('id') ?? 0);
        while ($from > 0 && $from <= $last) {
            $to = $from + self::PRUNE_RANGE - 1;
            $ids = DB::table('ai_retrieval_chunks')
                ->join('messages', 'messages.id', '=', 'ai_retrieval_chunks.message_id')
                ->whereBetween('ai_retrieval_chunks.id', [$from, $to])
                ->whereNotNull('messages.deleted_at')
                ->pluck('ai_retrieval_chunks.id')
                ->all();
            if ($ids !== []) {
                $removed += DB::table('ai_retrieval_chunks')->whereIn('id', $ids)->delete();
            }
            $from = $to + 1;
        }
        $this->line('ai_retrieval_pruned='.$removed);

        return self::SUCCESS;
    }

    /** No call is made here: the next pipeline job of the conversation does the work, inside the budgets. */
    private function reindex(): int
    {
        $conversationId = (int) $this->option('conversation');
        if ($conversationId < 1) {
            $this->error('Give --conversation=<id>.');

            return self::FAILURE;
        }

        DB::table('ai_retrieval_cursors')->where('conversation_id', $conversationId)->delete();
        $this->line('ai_retrieval_reindex='.$conversationId);

        return self::SUCCESS;
    }

    private function unknown(): int
    {
        $this->error('Unknown action. Use check, status, prune or reindex.');

        return self::FAILURE;
    }
}
