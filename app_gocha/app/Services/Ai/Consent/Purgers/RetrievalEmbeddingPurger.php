<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Services\Ai\Consent\AiDerivedDataPurger;
use App\Services\Ai\Retrieval\VectorStore;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The embeddings made from this person's messages, file names and voice
 * transcripts (4-03, docs/design/ai-retrieval.md section 5). Rows are found by
 * `sender_id`, whoever could search them. Only rows made up to the withdrawal
 * go: what was indexed after the person turned AI back on stays. Runs with the
 * retrieval flag off too, so switching the feature off never strands data.
 */
class RetrievalEmbeddingPurger implements AiDerivedDataPurger
{
    public function __construct(private VectorStore $store) {}

    public function purge(int $userId, ?CarbonInterface $before = null): void
    {
        // The purge list also runs on a server that has the code but not yet the migration.
        if (! Schema::hasTable('ai_retrieval_chunks')) {
            return;
        }

        $this->store->deleteForSender($userId, $before);

        // Their messages waiting to be looked at again: nothing of theirs is indexed
        // now, and a message they send after agreeing again is found by the cursor.
        DB::table('ai_retrieval_dirty')
            ->whereIn('message_id', DB::table('messages')->select('id')->where('sender_user_id', $userId))
            ->when($before !== null, fn ($query) => $query->where('created_at', '<=', $before))
            ->delete();
    }
}
