<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A refused business photo action (3-07): no rights statement, a Google-hosted
 * image, an unsupported or oversized file, the gallery is full, too many
 * imports. Rendered by the Handler as `{code, message, ...extra}` with the
 * given status (429 is retryable).
 */
class BusinessPhotoException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra  added to the error body
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}
