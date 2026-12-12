<?php

namespace App\Services\Ai\Tools;

use RuntimeException;

/**
 * A tool was refused at registration, or a call was refused before or after
 * it ran. The message names the tool and the rule, never arguments or data.
 */
class ToolRejectedException extends RuntimeException
{
    public const INVALID_TOOL = 'invalid_tool';

    public const UNKNOWN_TOOL = 'unknown_tool';

    public const INVALID_ARGUMENTS = 'invalid_arguments';

    public const TOO_MANY_CALLS = 'too_many_calls';

    public const WRONG_RESULT = 'wrong_result';

    public const SIDE_EFFECT = 'side_effect';

    public function __construct(public readonly string $reason, public readonly string $tool = '', public readonly string $detail = '')
    {
        parent::__construct('AI tool refused: '.$reason.($tool === '' ? '' : ' ('.$tool.')').($detail === '' ? '' : ': '.$detail).'.');
    }
}
