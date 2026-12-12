<?php

namespace App\Services\Ai\Output;

use RuntimeException;

/**
 * A model answer failed the output rules (4-04). The message names the rule
 * and the field only, never the content, so it is safe to log. The caller
 * discards the answer and falls back: the stored value stays, the original
 * text is shown, or the feature shows nothing.
 */
final class AiOutputRejectedException extends RuntimeException
{
    public const SCHEMA = 'schema';

    public const TOO_LONG = 'too_long';

    public const FORBIDDEN_CHARACTERS = 'forbidden_characters';

    public const URL = 'url';

    public const HTML = 'html';

    public const UNKNOWN_REFERENCE = 'unknown_reference';

    public const EMPTY = 'empty';

    public function __construct(public readonly string $reason, public readonly string $path = '')
    {
        parent::__construct('AI output rejected: '.$reason.($path === '' ? '' : ' at '.$path).'.');
    }
}
