<?php

namespace App\Services\Business\Extraction;

use RuntimeException;

/** Why an extraction run failed. The message is a short reason code, never content. */
class ExtractionException extends RuntimeException
{
    public const DISABLED = 'disabled';

    public const CONSENT = 'consent';

    public const SOURCE_MISSING = 'source_missing';

    public const BUDGET = 'budget';

    public const AI_ERROR = 'ai_error';

    public const REFUSED = 'refused';

    public const INVALID_OUTPUT = 'invalid_output';

    public const NOTHING_FOUND = 'nothing_found';

    public const TIMEOUT = 'timeout';

    public const SAVE_FAILED = 'save_failed';

    public const INTERNAL = 'internal';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
