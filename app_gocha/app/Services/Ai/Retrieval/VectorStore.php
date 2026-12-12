<?php

namespace App\Services\Ai\Retrieval;

use Carbon\CarbonInterface;

/**
 * Where the retrieval index keeps its embeddings and how the nearest ones are
 * found (4-03, docs/design/ai-retrieval.md section 2). Chosen by
 * `gocha.ai_retrieval.store`:
 *
 * - `blob`           BlobVectorStore: any database, exact cosine in PHP over a bounded set.
 * - `mariadb_vector` MariaDbVectorStore: MariaDB 11.7+, distance computed by the database.
 *
 * A managed store would be a third implementation of this interface.
 *
 * Access control is not the store's job and is never baked into a row:
 * nearest() is always given the conversations the asker is in right now, and
 * RetrievalSearch checks every hit against the messages table again.
 */
interface VectorStore
{
    public function name(): string;

    /**
     * Replace every chunk of one source of one message.
     *
     * @param  list<array{chunk_index: int, char_start: int, char_length: int, vector: list<float>}>  $chunks  unit vectors
     */
    public function replace(int $conversationId, int $messageId, int $senderId, string $messageType, string $source, string $contentHash, string $model, ?CarbonInterface $messageCreatedAt, array $chunks): void;

    /** @return int rows removed */
    public function deleteForMessage(int $messageId, ?string $source = null): int;

    /**
     * Every chunk of these messages, in one statement.
     *
     * @param  list<int>  $messageIds
     * @return int rows removed
     */
    public function deleteForMessages(array $messageIds): int;

    /**
     * Everything derived from one person's content, made up to $before (null: all).
     *
     * @return int rows removed
     */
    public function deleteForSender(int $senderId, ?CarbonInterface $before = null): int;

    /**
     * The chunks nearest to a unit query vector, best first. Only rows of
     * $query->conversationIds made with $query->model and its dimensions, and
     * of the message types and sources it names (empty: any).
     *
     * @param  list<float>  $vector
     * @return list<VectorHit>
     */
    public function nearest(array $vector, VectorQuery $query): array;
}
