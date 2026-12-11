<?php

namespace App\Services\Ai\Retrieval;

/** One chunk a vector search found. `score` is the cosine similarity (1 = same direction). */
final class VectorHit
{
    public function __construct(
        public readonly int $chunkId,
        public readonly int $messageId,
        public readonly int $conversationId,
        public readonly string $source,
        public readonly int $charStart,
        public readonly int $charLength,
        public readonly string $contentHash,
        public readonly float $score,
    ) {}
}
