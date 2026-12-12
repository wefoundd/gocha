<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Models\User;
use App\Services\Ai\Consent\AiDerivedDataPurger;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Retrieval\VectorStore;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The embeddings made from this person's messages, file names and voice
 * transcripts (4-03, docs/design/ai-retrieval.md section 5). Rows are found by
 * `sender_id`, whoever could search them. Runs with the retrieval flag off too,
 * so switching the feature off never strands data.
 *
 * Which rows go:
 * - the person does not allow `retrieval_index` now (the usual case: AI is
 *   still off): **all** of theirs, whatever `$before` says. Nothing of a person
 *   who does not allow the index may stay in it, also not a row stored a moment
 *   after the withdrawal time was taken;
 * - they allow it again (they turned AI back on before a late purge ran): only
 *   rows made up to the withdrawal, so what was indexed since stays.
 */
class RetrievalEmbeddingPurger implements AiDerivedDataPurger
{
    public function __construct(private VectorStore $store, private AiConsent $consent) {}

    public function purge(int $userId, ?CarbonInterface $before = null): void
    {
        // The purge list also runs on a server that has the code but not yet the migration.
        if (! Schema::hasTable('ai_retrieval_chunks')) {
            return;
        }

        if ($before !== null && ! $this->consent->canProcessContentOf(User::query()->find($userId), AiFeature::RETRIEVAL_INDEX)) {
            $before = null;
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
