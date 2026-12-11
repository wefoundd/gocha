<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * OpenAI answered with an error status. Carries the status, and the error
 * code from the body (`error.code`, e.g. `invalid_api_key`), so the breaker
 * and the gate can judge it. Never the error message: for a bad key it echoes
 * part of the key.
 */
class OpenAiHttpException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }

    public function isAuth(): bool
    {
        return in_array($this->status, [401, 403], true);
    }

    /**
     * The key itself was rejected (OpenAI's `invalid_api_key`): every call
     * would fail the same way. Other 401/403 answers (a project without
     * access to a model, a region refusal) concern one request.
     */
    public function isKeyRejected(): bool
    {
        return $this->status === 401 && $this->errorCode === 'invalid_api_key';
    }

    /** Overload or outage on their side, as opposed to a request we built wrongly. */
    public function isProviderFault(): bool
    {
        return in_array($this->status, [408, 429], true) || $this->status >= 500;
    }

    /**
     * Refused before any work was done (4xx other than 408 and 429): nothing
     * is billed, so a budget estimate taken for it is given back.
     */
    public function isRejectedRequest(): bool
    {
        return $this->status >= 400 && $this->status < 500 && ! in_array($this->status, [408, 429], true);
    }

    /** `error.code` from an OpenAI error body, when it is a plain identifier. */
    public static function codeFrom(mixed $payload): ?string
    {
        $code = is_array($payload) ? data_get($payload, 'error.code') : null;

        return is_string($code) && preg_match('/^[a-z0-9_.\-]{1,64}$/i', $code) === 1 ? $code : null;
    }
}
