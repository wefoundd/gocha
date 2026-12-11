<?php

namespace App\Services\Ai\Pipeline;

use LogicException;

/**
 * Proof that AiGate let a call through: budget taken, model chosen. The
 * tiered methods of MeteredOpenAiClient need one, so no code path can reach
 * OpenAI through them without passing the gate.
 *
 * It cannot be made by hand: the constructor is private and the only factory
 * is private too, called by AiBudget::reserve() right after the budgets were
 * taken (AiBudget binds a closure to this class for that). It cannot be
 * cloned or unserialized either, so every instance stands for one ledger row.
 */
final class AiReservation
{
    private function __construct(
        public readonly int $ledgerId,
        public readonly string $feature,
        public readonly ?int $userId,
        public readonly string $tier,
        public readonly string $model,
        public readonly int $estimateMicros,
        public readonly int $maxOutputTokens,
        /** The prompt the estimate was taken for: a bigger one is refused before sending. */
        public readonly int $maxPromptBytes,
        public readonly string $day,
        public readonly string $month,
        public readonly string $correlationId,
    ) {}

    /** Only reachable through a closure bound to this class (AiBudget::reserve). */
    private static function issue(
        int $ledgerId,
        string $feature,
        ?int $userId,
        string $tier,
        string $model,
        int $estimateMicros,
        int $maxOutputTokens,
        int $maxPromptBytes,
        string $day,
        string $month,
        string $correlationId,
    ): self {
        return new self($ledgerId, $feature, $userId, $tier, $model, $estimateMicros, $maxOutputTokens, $maxPromptBytes, $day, $month, $correlationId);
    }

    private function __clone() {}

    public function __serialize(): array
    {
        throw new LogicException('An AI reservation cannot be serialized.');
    }

    /** @param  array<mixed>  $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('An AI reservation cannot be unserialized.');
    }
}
