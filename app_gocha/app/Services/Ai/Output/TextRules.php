<?php

namespace App\Services\Ai\Output;

/**
 * What a piece of model-written text may contain (4-04). The default is the
 * strict one: no forbidden characters, no links, no HTML, and too long is
 * refused. A feature loosens a rule only by saying so here, in code.
 */
final class TextRules
{
    /** The answer is refused. */
    public const REJECT = 'reject';

    /** The offending part is taken out or replaced and the rest is kept. */
    public const NEUTRALISE = 'neutralise';

    /** Links only: allowed when the same link is in the prompt's data. */
    public const FROM_INPUT = 'from_input';

    public const ALLOW = 'allow';

    /**
     * @param  int  $maxChars  cap in characters
     * @param  int|null  $maxBytes  cap in bytes as well, for a column sized in bytes
     * @param  bool  $cutWhenTooLong  true: cut at the cap; false: refuse
     * @param  string  $forbidden  REJECT, NEUTRALISE (replace with $forbiddenReplacement) or ALLOW
     * @param  string  $urls  REJECT, NEUTRALISE (becomes "[link]"), FROM_INPUT or ALLOW
     * @param  string  $html  REJECT, NEUTRALISE (tags are taken out) or ALLOW
     * @param  bool  $singleLine  white space runs, line breaks included, become one space
     * @param  bool  $allowEmpty  false: an empty result is refused
     */
    public function __construct(
        public readonly int $maxChars = 2000,
        public readonly ?int $maxBytes = null,
        public readonly bool $cutWhenTooLong = false,
        public readonly string $forbidden = self::REJECT,
        public readonly string $forbiddenReplacement = ',',
        public readonly string $urls = self::REJECT,
        public readonly string $html = self::REJECT,
        public readonly bool $singleLine = false,
        public readonly bool $allowEmpty = true,
    ) {
    }
}
