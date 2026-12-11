<?php

namespace App\Services\Ai;

/** The answer of one tiered call with what it used. */
final class OpenAiCallResult
{
    /**
     * @param  array<string, mixed>  $json
     */
    public function __construct(
        public readonly array $json,
        public readonly string $model,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly int $latencyMs,
    ) {}
}
