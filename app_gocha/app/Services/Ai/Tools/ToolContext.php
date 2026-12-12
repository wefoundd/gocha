<?php

namespace App\Services\Ai\Tools;

use App\Models\User;

/**
 * Who a turn's tool calls run for. Set by our code from the signed-in
 * request, never from model output: a tool cannot be told to act as someone
 * else. It also counts the calls of the turn.
 */
final class ToolContext
{
    private int $calls = 0;

    public function __construct(
        public readonly User $user,
        public readonly string $correlationId,
        public readonly ?int $conversationId = null,
    ) {
    }

    public function calls(): int
    {
        return $this->calls;
    }

    /** @internal ToolRegistry only */
    public function countCall(): int
    {
        return ++$this->calls;
    }
}
