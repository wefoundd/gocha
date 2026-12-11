<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * A Structured Outputs answer that cannot be used: the model refused, the
 * answer was cut off, or it is not a JSON object. The message is a reason
 * code only, never model output.
 */
class OpenAiInvalidOutputException extends RuntimeException
{
    public const REFUSED = 'refused';

    public const INCOMPLETE = 'incomplete';

    public const NOT_JSON = 'not_json';
}
