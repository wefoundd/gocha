<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An order or reservation action that was refused (3-10). Rendered by the
 * Handler as `{code, message, ...extra}` with the given status.
 */
class OrderException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra  ids and statuses only, added to the error body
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
