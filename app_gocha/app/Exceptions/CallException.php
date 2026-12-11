<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A call action that was refused. Rendered by the Handler as
 * `{code, message, ...extra}` with the given status.
 */
class CallException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra  ids and states only, added to the error body
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 409,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}
