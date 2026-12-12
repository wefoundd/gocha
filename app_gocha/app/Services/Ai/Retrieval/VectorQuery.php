<?php

namespace App\Services\Ai\Retrieval;

use Carbon\CarbonInterface;

/** What a vector search may look at. The conversation ids are the asker's memberships at query time. */
final class VectorQuery
{
    /**
     * @param  list<int>  $conversationIds  never empty when a search runs
     * @param  list<int>  $excludeSenderIds  people blocked in either direction
     * @param  list<string>  $sources  empty: any
     * @param  list<string>  $types  message types, empty: any
     */
    public function __construct(
        public readonly array $conversationIds,
        public readonly string $model,
        public readonly int $dimensions,
        public readonly int $limit,
        public readonly int $candidateLimit,
        public readonly array $excludeSenderIds = [],
        public readonly ?int $senderId = null,
        public readonly ?CarbonInterface $from = null,
        public readonly ?CarbonInterface $to = null,
        public readonly array $sources = [],
        public readonly array $types = [],
    ) {}

    /** The same question, asking for $limit neighbours. */
    public function withLimit(int $limit): self
    {
        return new self($this->conversationIds, $this->model, $this->dimensions, $limit, $this->candidateLimit, $this->excludeSenderIds, $this->senderId, $this->from, $this->to, $this->sources, $this->types);
    }
}
