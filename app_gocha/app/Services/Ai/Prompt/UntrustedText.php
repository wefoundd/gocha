<?php

namespace App\Services\Ai\Prompt;

/**
 * Cleans text nobody at Gocha wrote before it goes into a prompt (4-04,
 * docs/design/ai-prompt-safety.md): chat messages, names, file names,
 * transcripts, website text, catalog text, search snippets, model output fed
 * back in. It only changes what could be read as prompt structure; the words
 * stay.
 *
 * The random marker of a request (PromptBuilder) is what keeps content inside
 * its data block. This class is the second line: a look-alike marker or a
 * hidden character never reaches the model as written.
 */
final class UntrustedText
{
    /**
     * Characters that are invisible or reorder what a reader sees: C0 and C1
     * controls except tab and newline, soft hyphen, zero-width space, word
     * joiner and friends, the bidi embedding, override and isolate controls,
     * the byte order mark, interlinear annotation marks and the Unicode "tag"
     * block (used to hide instructions in plain sight). Zero-width joiner and
     * non-joiner stay: emoji sequences and Persian and Arabic spelling need them.
     */
    private const INVISIBLE = '/[\x{00}-\x{08}\x{0B}\x{0C}\x{0E}-\x{1F}\x{7F}-\x{9F}\x{AD}\x{200B}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}]/u';

    /** Two or more of anything that looks like an opening angle bracket. */
    private const OPENERS = '/[<\x{FF1C}\x{FE64}\x{00AB}\x{300A}\x{3008}\x{2039}\x{27E8}\x{276E}]{2,}/u';

    /** Two or more of anything that looks like a closing angle bracket. */
    private const CLOSERS = '/[>\x{FF1E}\x{FE65}\x{00BB}\x{300B}\x{3009}\x{203A}\x{27E9}\x{276F}]{2,}/u';

    /**
     * Multi-line text for a data block, at most $maxChars characters.
     */
    public static function clean(string $text, int $maxChars): string
    {
        if ($maxChars <= 0 || $text === '') {
            return '';
        }

        // Bound the work first: nothing below makes the text longer.
        if (strlen($text) > $maxChars * 4) {
            $text = mb_strcut($text, 0, $maxChars * 4, 'UTF-8');
        }
        $text = self::withoutHidden($text);

        // Marker look-alikes: "<<DATA ...>>", "<<END DATA ...>>" in any bracket style,
        // and chat-template tokens such as "<|im_start|>".
        $text = preg_replace(self::OPENERS, "\u{2039}", $text) ?? '';
        $text = preg_replace(self::CLOSERS, "\u{203A}", $text) ?? '';
        $text = str_replace(['<|', '|>'], ["\u{2039}|", "|\u{203A}"], $text);

        return mb_substr($text, 0, $maxChars, 'UTF-8');
    }

    /**
     * Valid UTF-8, "\n" line breaks, and no control or invisible characters.
     * Also used on model output, where the marker rules above do not apply.
     */
    public static function withoutHidden(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}", "\u{0085}"], "\n", $text);

        return preg_replace(self::INVISIBLE, '', $text) ?? '';
    }

    /**
     * One line: the same cleaning, and every run of white space (line breaks
     * included) becomes one space. For a name, a file name, or one message in
     * a transcript, so the content cannot start a line of its own and pose as
     * another speaker or another entry.
     */
    public static function line(string $text, int $maxChars): string
    {
        // Cleaned at twice the cap so cut-off white space does not eat into it.
        $text = self::clean($text, $maxChars * 2);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, $maxChars, 'UTF-8');
    }

    /**
     * A value as JSON for a data block: every string and key inside is cleaned,
     * and "<", ">" are written as <, >, so nothing in it can form a marker.
     *
     * @param  int  $maxStringChars  cap for each string inside the value
     */
    public static function json(mixed $value, int $maxStringChars = 20000): string
    {
        return (string) json_encode(
            self::cleanValue($value, $maxStringChars, 0),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
    }

    private static function cleanValue(mixed $value, int $maxStringChars, int $depth): mixed
    {
        if (is_string($value)) {
            return self::clean($value, $maxStringChars);
        }
        if (! is_array($value)) {
            return is_scalar($value) || $value === null ? $value : null;
        }
        if ($depth >= 32) {
            return null;
        }

        $out = [];
        foreach ($value as $key => $child) {
            $out[is_string($key) ? self::line($key, 200) : $key] = self::cleanValue($child, $maxStringChars, $depth + 1);
        }

        return $out;
    }
}
