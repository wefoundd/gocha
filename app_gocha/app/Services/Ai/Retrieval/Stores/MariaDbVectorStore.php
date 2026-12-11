<?php

namespace App\Services\Ai\Retrieval\Stores;

use App\Services\Ai\Retrieval\VectorMath;
use App\Services\Ai\Retrieval\VectorQuery;
use Illuminate\Support\Facades\DB;

/**
 * MariaDB 11.7+: the same table and the same bytes as the blob store, but the
 * database computes the distance (`VEC_DISTANCE_COSINE`), so every chunk of
 * the asker's conversations is scored, not only the newest `candidateLimit`,
 * and no blob travels to PHP. Exact, no vector index: the membership filter
 * comes first, and an HNSW index filters after it has picked its neighbours,
 * which loses matches for a person in few chats (docs/design/ai-retrieval.md
 * section 2). Writes and deletes are the blob store's.
 */
class MariaDbVectorStore extends BlobVectorStore
{
    public function name(): string
    {
        return 'mariadb_vector';
    }

    public function nearest(array $vector, VectorQuery $query): array
    {
        if ($query->conversationIds === [] || $query->limit < 1 || count($vector) !== $query->dimensions) {
            return [];
        }

        $rows = $this->filtered(DB::table(self::TABLE), $query, self::TABLE)
            ->select(['id', 'message_id', 'conversation_id', 'source', 'char_start', 'char_length', 'content_hash'])
            // As hex: a bound string arrives as text, and the function wants bytes.
            ->selectRaw('VEC_DISTANCE_COSINE(embedding, UNHEX(?)) as distance', [bin2hex(VectorMath::pack($vector))])
            ->orderBy('distance')
            ->limit($query->limit)
            ->get();

        return $rows->map(fn (object $row) => $this->hit($row, 1.0 - (float) $row->distance))->all();
    }
}
