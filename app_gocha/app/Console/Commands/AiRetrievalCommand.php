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

    /** A safety net: delete-for-everyone already removes chunks while the flag is on. */
    private function prune(): int
    {
        if (! Schema::hasTable('ai_retrieval_chunks')) {
            $this->line('ai_retrieval_pruned=0');

            return self::SUCCESS;
        }

        $removed = DB::table('ai_retrieval_chunks')
            ->whereIn('message_id', DB::table('messages')->select('id')->whereNotNull('deleted_at'))
            ->delete();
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
