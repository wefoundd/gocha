<?php

namespace App\Services\Ai\Pipeline;

/**
 * Proof that AiGate let a call through: budget taken, model chosen. The
 * tiered methods of MeteredOpenAiClient need one, so no code path can reach
 * OpenAI through them without passing the gate.
 */
final class AiReservation
{
    public function __construct(
        public readonly int $ledgerId,
        public readonly string $feature,
        public readonly ?int $userId,
        public readonly string $tier,
        public readonly string $model,
        public readonly int $estimateMicros,
        public readonly int $maxOutputTokens,
        public readonly string $day,
        public readonly string $month,
        public readonly string $correlationId,
    ) {}
}
