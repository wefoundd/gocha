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
     * controls except tab and newline, soft hyphen, the combining grapheme
     * joiner, the Arabic letter mark, the Hangul fillers, zero-width space,
     * the left-to-right and right-to-left marks, word joiner and friends, the
     * bidi embedding, override and isolate controls, the byte order mark,
     * interlinear annotation marks, the variation selectors of the supplement
     * and the Unicode "tag" block (both used to hide text in plain sight).
     * Zero-width joiner and non-joiner stay: emoji sequences and Persian and
     * Arabic spelling need them. The emoji and text presentation selectors
     * (U+FE0E, U+FE0F) stay too, because model output keeps its emoji.
     */
    private const INVISIBLE = '/[\x{00}-\x{08}\x{0B}\x{0C}\x{0E}-\x{1F}\x{7F}-\x{9F}\x{AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{3164}\x{FE00}-\x{FE0D}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}\x{E0100}-\x{E01EF}]/u';

    /** Text going into a prompt loses the two presentation selectors as well. */
    private const PRESENTATION_SELECTORS = '/[\x{FE0E}\x{FE0F}]/u';

    /** Joiners that may sit between the brackets of a look-alike marker. */
    private const JOINERS = '[\x{200C}\x{200D}]*';

    /** Anything that looks like an opening angle bracket. */
    private const OPENER = '[<\x{FF1C}\x{FE64}\x{00AB}\x{300A}\x{3008}\x{2039}\x{27E8}\x{276E}\x{226A}\x{27EA}]';

    /** Anything that looks like a closing angle bracket. */
    private const CLOSER = '[>\x{FF1E}\x{FE65}\x{00BB}\x{300B}\x{3009}\x{203A}\x{27E9}\x{276F}\x{226B}\x{27EB}]';

    /** One glyph that looks like two brackets: it reads as "<<" or ">>" on its own. */
    private const DOUBLE_GLYPHS = ["\u{00AB}" => "\u{2039}", "\u{300A}" => "\u{2039}", "\u{226A}" => "\u{2039}", "\u{27EA}" => "\u{2039}",
        "\u{00BB}" => "\u{203A}", "\u{300B}" => "\u{203A}", "\u{226B}" => "\u{203A}", "\u{27EB}" => "\u{203A}"];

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
        $text = preg_replace(self::PRESENTATION_SELECTORS, '', $text) ?? '';

        // Marker look-alikes: "<<DATA ...>>", "<<END DATA ...>>" in any bracket style,
        // a single glyph that looks like a double bracket ("«", "《", "≪", "⟪"), runs
        // with joiners in between, and chat-template tokens such as "<|im_start|>".
        $text = strtr($text, self::DOUBLE_GLYPHS);
        $text = preg_replace('/'.self::OPENER.'(?:'.self::JOINERS.self::OPENER.')+/u', "\u{2039}", $text) ?? '';
        $text = preg_replace('/'.self::CLOSER.'(?:'.self::JOINERS.self::CLOSER.')+/u', "\u{203A}", $text) ?? '';
        $text = preg_replace('/[<\x{FF1C}\x{FE64}]'.self::JOINERS.'([|\x{FF5C}])/u', "\u{2039}$1", $text) ?? '';
        $text = preg_replace('/([|\x{FF5C}])'.self::JOINERS.'[>\x{FF1E}\x{FE65}]/u', "$1\u{203A}", $text) ?? '';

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
     * Hidden characters out, nothing else changed, at most $maxChars
     * characters. For the person's own words to the assistant (PromptBuilder
     * request() and history()), which are not in a data block: their code
     * ("std::cout << x", "a <| b") must reach the model as written. The marker
     * code is secret, so these words cannot close a block either.
     */
    public static function plain(string $text, int $maxChars): string
    {
        if ($maxChars <= 0 || $text === '') {
            return '';
        }
        if (strlen($text) > $maxChars * 4) {
            $text = mb_strcut($text, 0, $maxChars * 4, 'UTF-8');
        }
        $text = preg_replace(self::PRESENTATION_SELECTORS, '', self::withoutHidden($text)) ?? '';

        return mb_substr($text, 0, $maxChars, 'UTF-8');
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
