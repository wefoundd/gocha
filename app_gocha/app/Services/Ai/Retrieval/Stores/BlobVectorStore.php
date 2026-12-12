<?php

namespace App\Services\Ai\Retrieval\Stores;

use App\Services\Ai\Retrieval\VectorHit;
use App\Services\Ai\Retrieval\VectorMath;
use App\Services\Ai\Retrieval\VectorQuery;
use App\Services\Ai\Retrieval\VectorStore;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The portable store: embeddings as float32 blobs in `ai_retrieval_chunks`,
 * on any database (MariaDB 10.11, SQLite). A search reads the newest
 * `candidateLimit` chunks of the asker's conversations and scores them exactly
 * in PHP. Its limits are in docs/design/ai-retrieval.md section 6: fine for
 * one person's chats, not for a search across everyone.
 */
class BlobVectorStore implements VectorStore
{
    protected const TABLE = 'ai_retrieval_chunks';

    /** Candidate blobs loaded per query (about 2 KB each at 512 dimensions). */
    private const LOAD_PAGE = 500;

    public function name(): string
    {
        return 'blob';
    }

    public function replace(int $conversationId, int $messageId, int $senderId, string $messageType, string $source, string $contentHash, string $model, ?CarbonInterface $messageCreatedAt, array $chunks): void
    {
        DB::transaction(function () use ($conversationId, $messageId, $senderId, $messageType, $source, $contentHash, $model, $messageCreatedAt, $chunks) {
            $this->deleteForMessage($messageId, $source);

            $now = now();
            foreach ($chunks as $chunk) {
                DB::table(self::TABLE)->insert([
                    'conversation_id' => $conversationId,
                    'message_id' => $messageId,
                    'sender_id' => $senderId,
                    'source' => $source,
                    'message_type' => $messageType,
                    'chunk_index' => (int) $chunk['chunk_index'],
                    'char_start' => (int) $chunk['char_start'],
                    'char_length' => (int) $chunk['char_length'],
                    'content_hash' => $contentHash,
                    'model' => $model,
                    'dimensions' => count($chunk['vector']),
                    'embedding' => $this->blob(VectorMath::pack($chunk['vector'])),
                    'message_created_at' => $messageCreatedAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function deleteForMessage(int $messageId, ?string $source = null): int
    {
        return DB::table(self::TABLE)
            ->where('message_id', $messageId)
            ->when($source !== null, fn (Builder $query) => $query->where('source', $source))
            ->delete();
    }

    public function deleteForMessages(array $messageIds): int
    {
        $removed = 0;
        foreach (array_chunk(array_values(array_unique(array_map('intval', $messageIds))), 500) as $ids) {
            $removed += DB::table(self::TABLE)->whereIn('message_id', $ids)->delete();
        }

        return $removed;
    }

    public function deleteForSender(int $senderId, ?CarbonInterface $before = null): int
    {
        return DB::table(self::TABLE)
            ->where('sender_id', $senderId)
            ->when($before !== null, fn (Builder $query) => $query->where('created_at', '<=', $before))
            ->delete();
    }

    public function nearest(array $vector, VectorQuery $query): array
    {
        if ($query->conversationIds === [] || $query->limit < 1 || count($vector) !== $query->dimensions) {
            return [];
        }

        // 1. Which chunks: the newest `candidateLimit` of the asker's conversations.
        // Every column this reads is in `ai_retrieval_chunks_candidates_index`, so
        // it is answered from the index alone and no blob is read for a chunk that
        // is not a candidate. When a person has more chunks, the oldest are not scored.
        $ids = $this->filtered(DB::table(self::TABLE), $query, self::TABLE)
            ->orderByDesc('message_created_at')
            ->orderByDesc('id')
            ->limit(max(1, $query->candidateLimit))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // 2. Their blobs, by primary key, a page at a time.
        $best = [];
        $floor = -INF;
        foreach (array_chunk($ids, self::LOAD_PAGE) as $page) {
            $rows = DB::table(self::TABLE)
                ->whereIn('id', $page)
                ->get(['id', 'message_id', 'conversation_id', 'source', 'char_start', 'char_length', 'content_hash', 'embedding']);
            foreach ($rows as $row) {
                $candidate = VectorMath::unpack($this->bytes($row->embedding));
                if (count($candidate) !== $query->dimensions) {
                    continue;
                }
                $score = VectorMath::dot($vector, $candidate);
                if (count($best) >= $query->limit && $score <= $floor) {
                    continue;
                }
                unset($row->embedding);
                $best[] = [$score, $row];
                if (count($best) > $query->limit * 2) {
                    $best = $this->top($best, $query->limit);
                    $floor = $best[count($best) - 1][0];
                }
            }
        }

        return array_map(
            fn (array $pair) => $this->hit($pair[1], (float) $pair[0]),
            $this->top($best, $query->limit),
        );
    }

    /**
     * The membership, model and filter conditions every implementation applies.
     * Every column here is in `ai_retrieval_chunks_candidates_index`.
     */
    protected function filtered(Builder $builder, VectorQuery $query, string $table): Builder
    {
        return $builder
            ->whereIn($table.'.conversation_id', $query->conversationIds)
            ->where($table.'.model', $query->model)
            ->where($table.'.dimensions', $query->dimensions)
            ->when($query->excludeSenderIds !== [], fn (Builder $inner) => $inner->whereNotIn($table.'.sender_id', $query->excludeSenderIds))
            ->when($query->senderId !== null, fn (Builder $inner) => $inner->where($table.'.sender_id', $query->senderId))
            ->when($query->from !== null, fn (Builder $inner) => $inner->where($table.'.message_created_at', '>=', $query->from))
            ->when($query->to !== null, fn (Builder $inner) => $inner->where($table.'.message_created_at', '<=', $query->to))
            ->when($query->sources !== [], fn (Builder $inner) => $inner->whereIn($table.'.source', $query->sources))
            ->when($query->types !== [], fn (Builder $inner) => $inner->whereIn($table.'.message_type', $query->types));
    }

    protected function hit(object $row, float $score): VectorHit
    {
        return new VectorHit(
            (int) $row->id,
            (int) $row->message_id,
            (int) $row->conversation_id,
            (string) $row->source,
            (int) $row->char_start,
            (int) $row->char_length,
            (string) $row->content_hash,
            $score,
        );
    }

    /**
     * @param  list<array{0: float, 1: object}>  $scored
     * @return list<array{0: float, 1: object}>
     */
    private function top(array $scored, int $limit): array
    {
        // Equal scores: the newer chunk first, whatever order the page was read in.
        usort($scored, fn (array $a, array $b) => [$b[0], (int) $b[1]->id] <=> [$a[0], (int) $a[1]->id]);

        return array_slice($scored, 0, $limit);
    }

    /** SQLite keeps a bound string as text; bind the bytes as a blob there. */
    private function blob(string $bytes): mixed
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? DB::raw("x'".bin2hex($bytes)."'")
            : $bytes;
    }

    private function bytes(mixed $value): string
    {
        if (is_resource($value)) {
            return (string) stream_get_contents($value);
        }

        return (string) $value;
    }
}
