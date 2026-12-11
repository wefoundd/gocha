<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * A tiered call was answered, and billed, but the content cannot be used.
 * Carries the usage so the ledger records the real cost.
 */
class OpenAiUnusableAnswerException extends RuntimeException
{
    public function __construct(string $message, public readonly OpenAiCallResult $result)
    {
        parent::__construct($message);
    }
}
