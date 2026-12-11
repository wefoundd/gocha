<?php

namespace App\Services\Business\Extraction;

use RuntimeException;

/** The business already keeps the maximum number of uploads. */
class UploadLimitException extends RuntimeException
{
    public function __construct(public readonly int $max)
    {
        parent::__construct('upload_limit');
    }
}
