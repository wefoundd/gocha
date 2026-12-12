<?php

namespace App\Services\Ai\Output;

/**
 * Finds what a client could turn into a link in model-written text (4-04,
 * docs/design/ai-prompt-safety.md section 4), and compares links.
 *
 * Detection runs on normalise()d text: NFKC (full-width and other look-alike
 * letters and dots become ASCII), an ideographic full stop between two ASCII
 * letters or digits becomes a dot, and zero-width joiners are dropped. Then:
 *
 * - a scheme ("https://", "gocha://"), "www.", and the scripting and mail
 *   schemes ("javascript:", "mailto:", "data:..." with a type or a ";"/",");
 * - an IPv4 address, with an optional port and path;
 * - "name.tld" followed by a path, a query, a fragment or a port, whatever the
 *   ending;
 * - a bare "name.tld" with a common ending. Endings that are also words count
 *   in lower case only, so a sentence with a missing space ("done.So") is not
 *   a link, and endings that are mostly words or file types (.app, .store,
 *   .shop, .online, .zip) are not on the list. Gocha's own domains
 *   (`gocha.ai.own_domains`) written bare are the product's name, not a link.
 *
 * A link starts after a character that is not an ASCII letter or digit (CJK
 * text may touch it) and ends at the last character of the RFC 3986 set
 * that is not closing punctuation, so the text after it is never swallowed.
 * An email address is one unit and is not a link: its domain is never matched
 * on its own.
 */
final class LinkFinder
{
    /** RFC 3986: unreserved, reserved and "%". */
    private const CHARS = 'A-Za-z0-9\-._\~:/?#\[\]@!$&\'()*+,;=%';

    /** A link does not end on sentence or closing punctuation. */
    private const LAST = 'A-Za-z0-9\-_\~/#=&%+@$*';

    private const LABEL = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';

    /** Endings that count in any case. */
    private const ENDINGS_ANY_CASE = 'com|net|org|io|ai|co|ly|xyz|biz|gg|tv|ru|cn|uk|de|fr|es|nl|pl|br|jp|kr|au|ca|eu|ch|se|cz|tr|ir|pk|ae|vn|ph|sg|hk|tw|mx|ar|za|ng|ua|su|cc|ws|gl|fm|gd|tk|ml|ga|cf|gq|icu|buzz|cfd|sbs|bond|club';

    /** Endings that are also words: lower case only. */
    private const ENDINGS_LOWER = 'me|to|so|in|it|be|us|at|is|id|sh|la|am|my|info|dev';

    /**
     * The text links are looked for in.
     */
    public static function normalise(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        } else {
            // Full-width ASCII at least.
            $text = preg_replace_callback('/[\x{FF01}-\x{FF5E}]/u', fn ($m) => chr(mb_ord($m[0], 'UTF-8') - 0xFEE0), $text) ?? $text;
        }
        $text = preg_replace('/[\x{200C}\x{200D}]/u', '', $text) ?? $text;

        return preg_replace('/(?<=[A-Za-z0-9])[\x{3002}\x{FF61}](?=[A-Za-z0-9])/u', '.', $text) ?? $text;
    }

    /**
     * Whether normalised text holds a link.
     */
    public static function has(string $normalised): bool
    {
        return self::find($normalised) !== [];
    }

    /**
     * The links in normalised text, in order.
     *
     * @param  bool  $loose  also a bare "name.tld" with any ending (for the prompt's input, where a wider net only allows more)
     * @return list<string>
     */
    public static function find(string $normalised, bool $loose = false): array
    {
        $found = [];
        self::replace($normalised, function (string $link) use (&$found): string {
            $found[] = $link;

            return $link;
        }, $loose);

        return $found;
    }

    /**
     * Normalised text with every link passed through $replace.
     *
     * @param  callable(string): string  $replace
     */
    public static function replace(string $normalised, callable $replace, bool $loose = false): string
    {
        $patterns = [self::pattern()];
        if ($loose) {
            $patterns[] = self::loosePattern();
        }
        foreach ($patterns as $pattern) {
            $normalised = preg_replace_callback($pattern, function (array $m) use ($replace): string {
                if (isset($m['bare']) && $m['bare'] !== '' && self::ownDomain($m['bare'])) {
                    return $m[0];
                }

                return $replace($m[0]);
            }, $normalised) ?? $normalised;
        }

        return $normalised;
    }

    /**
     * The form two links are compared in: no scheme for web links (http,
     * https), no "www.", the scheme and host in lower case, the rest
     * percent-decoded and ended where a link in text would end, no trailing
     * punctuation or slash.
     */
    public static function key(string $link): string
    {
        $link = rtrim($link, ".,;:!?'\")]}>");
        $scheme = '';
        if (preg_match('~^([A-Za-z][A-Za-z0-9+.-]*)://~', $link, $m) === 1) {
            $link = substr($link, strlen($m[0]));
            $lower = strtolower($m[1]);
            $scheme = in_array($lower, ['http', 'https'], true) ? '' : $lower.'://';
        } elseif (preg_match('~^([A-Za-z][A-Za-z0-9+.-]*)\s*:~', $link, $m) === 1 && preg_match('~^'.self::LABEL.'\.~', $link) !== 1) {
            // javascript:, mailto:, data:
            $rest = (string) preg_replace('~\s+~', '', substr($link, strlen($m[0])));

            return strtolower($m[1]).':'.rtrim(self::cut(rawurldecode($rest)), ".,;:!?'\")]}>");
        }

        $split = strcspn($link, '/?#');
        $host = strtolower(substr($link, 0, $split));
        $host = (string) preg_replace('~^www\.~', '', $host);
        $rest = self::cut(rawurldecode(substr($link, $split)));

        return $scheme.rtrim($host.rtrim($rest, ".,;:!?'\")]}>"), '/?#');
    }

    /** Cut where a link written in text would end. */
    private static function cut(string $value): string
    {
        return preg_match('~^['.self::CHARS.']*~', $value, $m) === 1 ? $m[0] : '';
    }

    private static function ownDomain(string $host): bool
    {
        $host = strtolower($host);
        foreach ((array) config('gocha.ai.own_domains', ['gocha.ai']) as $own) {
            if (is_string($own) && $own !== '' && ($host === strtolower($own) || str_ends_with($host, '.'.strtolower($own)))) {
                return true;
            }
        }

        return false;
    }

    private static function pattern(): string
    {
        static $pattern = null;
        if ($pattern !== null) {
            return $pattern;
        }

        $tail = '(?:['.self::CHARS.']*['.self::LAST.'])?';
        $before = '(?<![A-Za-z0-9])';
        $domain = '(?:'.self::LABEL.'\.)+(?:[A-Za-z]{2,24}|xn--[A-Za-z0-9-]{2,59})';
        $octet = '(?:25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])';

        $alternatives = [
            // A scheme: https://, ftp://, gocha://
            '(?<![A-Za-z0-9+.-])[A-Za-z][A-Za-z0-9+.-]{1,15}://'.$tail,
            // www.
            '(?<![A-Za-z0-9.-])www\.[A-Za-z0-9]'.$tail,
            // Scripting and mail schemes without "//".
            $before.'(?:javascript|vbscript|mailto|intent)\s*:(?=\S)'.$tail,
            // data: with a type, or with ";" or "," right away.
            $before.'data:(?:[a-z]+/[a-z0-9.+-]*|(?=[;,]))'.$tail,
            // IPv4, with an optional port and path.
            '(?<![A-Za-z0-9.])'.$octet.'(?:\.'.$octet.'){3}(?![0-9A-Za-z]|\.[0-9])(?::[0-9]{1,5})?(?:[/?#]'.$tail.')?',
            // A domain with a path, query, fragment or port: a link whatever the ending.
            '(?<![A-Za-z0-9.@_-])'.$domain.'(?::[0-9]{1,5}(?:[/?#]'.$tail.')?|[/?#]'.$tail.')',
            // A bare domain with a common ending. Never part of an email address.
            '(?<![A-Za-z0-9.@_-])(?<bare>(?:'.self::LABEL.'\.)+(?:(?i:'.self::ENDINGS_ANY_CASE.')|(?-i:'.self::ENDINGS_LOWER.')))(?![A-Za-z0-9@]|[.-][A-Za-z0-9])',
        ];

        return $pattern = '~'.implode('|', $alternatives).'~iu';
    }

    /** Any bare "name.tld", for the input side only. */
    private static function loosePattern(): string
    {
        return '~(?<![A-Za-z0-9.@_-])(?<bare>(?:'.self::LABEL.'\.)+[A-Za-z]{2,24})(?![A-Za-z0-9@]|[.-][A-Za-z0-9])~u';
    }
}
