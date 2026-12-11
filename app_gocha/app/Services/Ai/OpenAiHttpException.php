<?php

namespace App\Services\Ai;

use RuntimeException;

/** OpenAI answered with an error status. Carries the status so the breaker can judge it. */
class OpenAiHttpException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public function isAuth(): bool
    {
        return in_array($this->status, [401, 403], true);
    }

    /** Overload or outage on their side, as opposed to a request we built wrongly. */
    public function isProviderFault(): bool
    {
        return in_array($this->status, [408, 429], true) || $this->status >= 500;
    }
}
