<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A refused business chat (3-02): listing not open for messages, own business,
 * a block, or too many new business chats. Rendered by the Handler as
 * `{code, message, ...extra}` with the given status.
 */
class BusinessChatException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra  added to the error body (retryAfterSeconds on 429)
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 403,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}
