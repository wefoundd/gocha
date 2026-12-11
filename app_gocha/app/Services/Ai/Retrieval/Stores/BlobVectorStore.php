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

    public function name(): string
    {
        return 'blob';
    }

    public function replace(int $conversationId, int $messageId, int $senderId, string $source, string $contentHash, string $model, ?CarbonInterface $messageCreatedAt, array $chunks): void
    {
        DB::transaction(function () use ($conversationId, $messageId, $senderId, $source, $contentHash, $model, $messageCreatedAt, $chunks) {
            $this->deleteForMessage($messageId, $source);

            $now = now();
            foreach ($chunks as $chunk) {
                DB::table(self::TABLE)->insert([
                    'conversation_id' => $conversationId,
                    'message_id' => $messageId,
                    'sender_id' => $senderId,
                    'source' => $source,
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

        // Newest first: when a person has more chunks than the candidate limit, the oldest are not scored.
        $rows = $this->filtered(DB::table(self::TABLE), $query, self::TABLE)
            ->orderByDesc('message_created_at')
            ->orderByDesc('id')
            ->limit(max(1, $query->candidateLimit))
            ->cursor();

        $best = [];
        $floor = -INF;
        foreach ($rows as $row) {
            $candidate = VectorMath::unpack($this->bytes($row->embedding));
            if (count($candidate) !== $query->dimensions) {
                continue;
            }
            $score = VectorMath::dot($vector, $candidate);
            if (count($best) >= $query->limit && $score <= $floor) {
                continue;
            }
            $best[] = [$score, $row];
            if (count($best) > $query->limit * 2) {
                $best = $this->top($best, $query->limit);
                $floor = $best[count($best) - 1][0];
            }
        }

        return array_map(
            fn (array $pair) => $this->hit($pair[1], (float) $pair[0]),
            $this->top($best, $query->limit),
        );
    }

    /** The membership, model and filter conditions every implementation applies. */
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
            ->when($query->sources !== [], fn (Builder $inner) => $inner->whereIn($table.'.source', $query->sources));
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
        usort($scored, fn (array $a, array $b) => $b[0] <=> $a[0]);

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
