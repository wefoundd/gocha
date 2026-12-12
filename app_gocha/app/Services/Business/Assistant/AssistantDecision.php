<?php

namespace App\Services\Business\Assistant;

/**
 * What the business assistant does with one checked answer (4-10): send the
 * reply, or hand over to the owner. `reason` is a code for logs and the
 * evaluation set, never content.
 */
final class AssistantDecision
{
    public const ANSWER = 'answer';

    public const HANDOVER = 'handover';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $reply,
        public readonly string $reason,
        public readonly ?string $topic,
    ) {}

    public static function answer(string $reply, string $topic): self
    {
        return new self(self::ANSWER, $reply, 'answered', $topic);
    }

    public static function handover(string $reason, ?string $topic = null): self
    {
        return new self(self::HANDOVER, null, $reason, $topic);
    }

    public function isAnswer(): bool
    {
        return $this->kind === self::ANSWER;
    }
}
