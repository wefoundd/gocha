<?php

namespace App\Services\WebsiteReader;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use Throwable;

/**
 * Turns one fetched HTML page into plain data (3-04): visible text, title,
 * description, JSON-LD, link and image candidates, contact hints.
 *
 * Everything returned is untrusted text written by whoever controls the
 * page. Nothing here is executed, rendered or followed. Images are URLs
 * only; they are not downloaded. Hidden text is removed where the markup
 * says so, but text hidden by a stylesheet cannot be detected without a
 * browser, so the output must still be treated as hostile (see
 * docs/design/website-reader.md).
 */
class HtmlExtractor
{
    private const REMOVED_TAGS = [
        'script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'frame', 'object', 'embed',
        'head', 'input', 'textarea', 'select', 'datalist', 'audio', 'video', 'map', 'dialog',
    ];

    private const BLOCK_TAGS = [
        'address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'body' => 1, 'dd' => 1, 'details' => 1,
        'div' => 1, 'dl' => 1, 'dt' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1,
        'form' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'header' => 1, 'hr' => 1,
        'li' => 1, 'main' => 1, 'nav' => 1, 'ol' => 1, 'p' => 1, 'pre' => 1, 'section' => 1, 'summary' => 1,
        'table' => 1, 'tr' => 1, 'ul' => 1, 'caption' => 1, 'thead' => 1, 'tbody' => 1, 'tfoot' => 1,
    ];

    /** Inline styles that hide an element. */
    private const HIDING_STYLE = '~(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*(?:hidden|collapse)|opacity\s*:\s*0(?:\.0+)?|font-size\s*:\s*0(?:\.0+)?[a-z%]*)\s*(?:!important\s*)?(?:;|$)~i';

    /**
     * Characters that are invisible when rendered: soft hyphen, zero-width
     * space, direction marks and overrides, word joiner and invisible
     * operators, isolates, BOM, and the Unicode "tag" block that can smuggle
     * hidden ASCII. Zero-width joiner and non-joiner stay: Persian, Indic
     * scripts and emoji need them.
     */
    private const INVISIBLE = '/[\x{00AD}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    private const MAX_LINKS = 400;

    private const MAX_JSON_LD_BLOCKS = 10;

    private const MAX_JSON_LD_BYTES = 100_000;

    private const MAX_JSON_LD_NODES = 1500;

    /**
     * @return array{
     *     title: string, description: string, siteName: string, text: string, textTruncated: bool,
     *     links: list<array{url: string, text: string}>,
     *     images: list<array{url: string, alt: string, source: string, sameSite: bool}>,
     *     jsonLd: list<mixed>, emails: list<string>, phones: list<string>, addresses: list<string>
     * }
     */
    public function extract(string $html, SafeUrl $pageUrl, string $contentType, int $maxTextChars, int $maxImages): array
    {
        $empty = [
            'title' => '', 'description' => '', 'siteName' => '', 'text' => '', 'textTruncated' => false,
            'links' => [], 'images' => [], 'jsonLd' => [], 'emails' => [], 'phones' => [], 'addresses' => [],
        ];

        $dom = $this->load($html, $contentType);
        if ($dom === null) {
            return $empty;
        }
        $xpath = new DOMXPath($dom);

        $base = $pageUrl;
        $baseHref = $this->firstAttribute($xpath, '//base[@href]', 'href');
        if ($baseHref !== '') {
            try {
                $base = $pageUrl->resolve($baseHref);
            } catch (WebsiteReadException) {
                $base = $pageUrl;
            }
        }

        $meta = $this->meta($xpath);
        $titleNode = $xpath->query('//title')->item(0);
        $title = $this->line($titleNode?->textContent ?? '', 300);
        if ($title === '') {
            $title = $this->line($meta['og:title'] ?? '', 300);
        }

        // Read these before anything is removed: menus that hold the links are
        // often hidden until tapped, and JSON-LD lives in script tags.
        $jsonLd = $this->jsonLd($xpath);
        [$links, $emails, $phones] = $this->links($xpath, $base);
        $images = $this->images($xpath, $meta, $base, $pageUrl, $maxImages);
        $addresses = $this->addresses($xpath);

        [$text, $truncated] = $this->visibleText($dom, $xpath, $maxTextChars);

        foreach ($this->emailsIn($text) as $email) {
            $emails[] = $email;
        }
        foreach ($this->phonesIn($text) as $phone) {
            $phones[] = $phone;
        }

        return [
            'title' => $title,
            'description' => $this->line($meta['description'] ?? ($meta['og:description'] ?? ''), 1000),
            'siteName' => $this->line($meta['og:site_name'] ?? '', 200),
            'text' => $text,
            'textTruncated' => $truncated,
            'links' => $links,
            'images' => $images,
            'jsonLd' => $jsonLd,
            'emails' => array_slice(array_values(array_unique($emails)), 0, 10),
            'phones' => array_slice(array_values(array_unique($phones)), 0, 10),
            'addresses' => array_slice(array_values(array_unique($addresses)), 0, 5),
        ];
    }

    private function load(string $html, string $contentType): ?DOMDocument
    {
        $html = str_replace("\0", '', $html);
        if (trim($html) === '') {
            return null;
        }

        $charset = '';
        if (preg_match('/charset\s*=\s*["\']?([A-Za-z0-9._:-]+)/i', $contentType, $m) === 1
            || preg_match('/<meta[^>]+charset\s*=\s*["\']?([A-Za-z0-9._:-]+)/i', substr($html, 0, 4096), $m) === 1) {
            $charset = strtoupper($m[1]);
        }
        if ($charset !== '' && $charset !== 'UTF-8' && $charset !== 'UTF8') {
            try {
                $converted = @mb_convert_encoding($html, 'UTF-8', $charset);
                if (is_string($converted) && $converted !== '') {
                    $html = $converted;
                }
            } catch (Throwable) {
                // Unknown charset name: fall through and scrub as UTF-8.
            }
        }
        $html = mb_scrub($html, 'UTF-8');

        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            // The HTML parser loads no external entity or DTD; NONET forbids network access outright.
            $loaded = $dom->loadHTML(
                '<?xml encoding="UTF-8">'.$html,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT,
            );

            return $loaded ? $dom : null;
        } catch (Throwable) {
            return null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return array<string, string> lowercased name/property => content (first one wins)
     */
    private function meta(DOMXPath $xpath): array
    {
        $meta = [];
        foreach ($xpath->query('//meta[@content]') ?: [] as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            $key = strtolower(trim($node->getAttribute('property') ?: $node->getAttribute('name')));
            if ($key !== '' && ! isset($meta[$key])) {
                $meta[$key] = $node->getAttribute('content');
            }
        }

        return $meta;
    }

    /**
     * JSON-LD parsed as data. Strings inside are capped and cleaned like any
     * other page text; they are just as untrusted.
     *
     * @return list<mixed>
     */
    private function jsonLd(DOMXPath $xpath): array
    {
        $blocks = [];
        foreach ($xpath->query('//script[@type]') ?: [] as $node) {
            if (count($blocks) >= self::MAX_JSON_LD_BLOCKS) {
                break;
            }
            if (! $node instanceof DOMElement || strtolower(trim($node->getAttribute('type'))) !== 'application/ld+json') {
                continue;
            }
            $raw = trim($node->textContent);
            if ($raw === '' || strlen($raw) > self::MAX_JSON_LD_BYTES) {
                continue;
            }
            $decoded = json_decode($raw, true, 32);
            if (! is_array($decoded)) {
                continue;
            }
            $nodes = 0;
            $blocks[] = $this->cleanJson($decoded, 0, $nodes);
        }

        return $blocks;
    }

    private function cleanJson(mixed $value, int $depth, int &$nodes): mixed
    {
        $nodes++;
        if (is_array($value)) {
            if ($depth >= 12) {
                return null;
            }
            $clean = [];
            foreach ($value as $key => $item) {
                if ($nodes >= self::MAX_JSON_LD_NODES) {
                    break;
                }
                $clean[is_string($key) ? $this->line($key, 100) : $key] = $this->cleanJson($item, $depth + 1, $nodes);
            }

            return $clean;
        }
        if (is_string($value)) {
            return $this->line($value, 2000);
        }

        return is_int($value) || is_float($value) || is_bool($value) ? $value : null;
    }

    /**
     * @return array{0: list<array{url: string, text: string}>, 1: list<string>, 2: list<string>}
     */
    private function links(DOMXPath $xpath, SafeUrl $base): array
    {
        $links = [];
        $emails = [];
        $phones = [];
        $seen = [];
        $examined = 0;

        foreach ($xpath->query('//a[@href]') ?: [] as $node) {
            if (! $node instanceof DOMElement || ++$examined > self::MAX_LINKS) {
                break;
            }
            $href = trim($node->getAttribute('href'));
            if ($href === '' || $href[0] === '#') {
                continue;
            }

            if (stripos($href, 'mailto:') === 0) {
                foreach ($this->emailsIn(rawurldecode(substr($href, 7))) as $email) {
                    $emails[] = $email;
                }

                continue;
            }
            if (stripos($href, 'tel:') === 0) {
                $phone = $this->phone(rawurldecode(substr($href, 4)));
                if ($phone !== null) {
                    $phones[] = $phone;
                }

                continue;
            }

            try {
                $url = $base->resolve($href);
            } catch (WebsiteReadException) {
                continue;   // javascript:, data:, other schemes, internal hosts, odd ports
            }
            // Same site only: the reader never leaves the owner's website.
            if ($url->siteKey() !== $base->siteKey()) {
                continue;
            }
            $key = (string) $url;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $links[] = ['url' => $key, 'text' => $this->line($node->textContent, 100)];
        }

        return [$links, $emails, $phones];
    }

    /**
     * Image candidates as absolute URLs. Only the URL is kept; nothing is
     * downloaded here and 3-07 must fetch through SafeFetcher rules.
     *
     * @param  array<string, string>  $meta
     * @return list<array{url: string, alt: string, source: string, sameSite: bool}>
     */
    private function images(DOMXPath $xpath, array $meta, SafeUrl $base, SafeUrl $pageUrl, int $max): array
    {
        $images = [];
        $add = function (string $reference, string $alt, string $source) use (&$images, $base, $pageUrl, $max): void {
            $reference = trim($reference);
            if ($reference === '' || count($images) >= $max || stripos($reference, 'data:') === 0) {
                return;
            }
            try {
                $url = $base->resolve($reference);
            } catch (WebsiteReadException) {
                return;
            }
            $key = (string) $url;
            if (isset($images[$key])) {
                return;
            }
            $images[$key] = [
                'url' => $key,
                'alt' => $this->line($alt, 200),
                'source' => $source,
                'sameSite' => $url->siteKey() === $pageUrl->siteKey(),
            ];
        };

        foreach (['og:image:secure_url', 'og:image', 'og:image:url', 'twitter:image'] as $key) {
            if (isset($meta[$key])) {
                $add($meta[$key], '', 'og');
            }
        }

        foreach ($xpath->query('//img') ?: [] as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            if (count($images) >= $max) {
                break;
            }
            // Skip spacers and tracking pixels.
            $tiny = false;
            foreach (['width', 'height'] as $dimension) {
                $value = trim($node->getAttribute($dimension));
                if ($value !== '' && ctype_digit($value) && (int) $value < 50) {
                    $tiny = true;
                }
            }
            if ($tiny) {
                continue;
            }

            $src = trim($node->getAttribute('src'));
            if ($src === '' || stripos($src, 'data:') === 0) {
                // Lazy-loaded images keep the real address elsewhere.
                $src = trim($node->getAttribute('data-src') ?: $node->getAttribute('data-lazy-src'));
            }
            if ($src === '') {
                $srcset = trim($node->getAttribute('srcset') ?: $node->getAttribute('data-srcset'));
                $src = $srcset === '' ? '' : (preg_split('/[\s,]+/', $srcset)[0] ?? '');
            }
            $add($src, $node->getAttribute('alt'), 'img');
        }

        return array_values($images);
    }

    /**
     * @return list<string>
     */
    private function addresses(DOMXPath $xpath): array
    {
        $addresses = [];
        foreach ($xpath->query('//address | //*[@itemprop="address"]') ?: [] as $node) {
            $text = $this->line($node->textContent, 300);
            if (mb_strlen($text) >= 8) {
                $addresses[] = $text;
            }
            if (count($addresses) >= 10) {
                break;
            }
        }

        return $addresses;
    }

    /**
     * @return array{0: string, 1: bool} text, truncated
     */
    private function visibleText(DOMDocument $dom, DOMXPath $xpath, int $maxChars): array
    {
        $remove = [];
        foreach (self::REMOVED_TAGS as $tag) {
            foreach ($dom->getElementsByTagName($tag) as $node) {
                $remove[] = $node;
            }
        }
        foreach ($xpath->query('//*[@hidden] | //*[@aria-hidden="true"] | //*[@style]') ?: [] as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            if ($node->hasAttribute('hidden')
                || strtolower($node->getAttribute('aria-hidden')) === 'true'
                || preg_match(self::HIDING_STYLE, $node->getAttribute('style')) === 1) {
                $remove[] = $node;
            }
        }
        foreach ($remove as $node) {
            $node->parentNode?->removeChild($node);
        }

        $root = $dom->getElementsByTagName('body')->item(0) ?? $dom->documentElement;
        if (! $root instanceof DOMNode) {
            return ['', false];
        }

        // Iterative walk: a deeply nested page cannot exhaust the PHP stack.
        $parts = [];
        $bytes = 0;
        $byteLimit = $maxChars * 8;
        $stack = [[$root, false]];
        while ($stack !== [] && $bytes <= $byteLimit) {
            [$node, $closing] = array_pop($stack);

            if ($node instanceof DOMText) {
                // Line breaks in the source are just spaces; only elements break lines.
                $value = strtr($node->nodeValue ?? '', "\r\n", '  ');
                $parts[] = $value;
                $bytes += strlen($value);

                continue;
            }
            if (! $node instanceof DOMElement) {
                continue;   // comments, processing instructions
            }

            $tag = strtolower($node->nodeName);
            $block = isset(self::BLOCK_TAGS[$tag]);
            if ($closing) {
                if ($block) {
                    $parts[] = "\n";
                }

                continue;
            }
            if ($tag === 'br') {
                $parts[] = "\n";

                continue;
            }
            $parts[] = $block ? "\n" : ($tag === 'td' || $tag === 'th' ? ' ' : '');

            $stack[] = [$node, true];
            for ($child = $node->lastChild; $child !== null; $child = $child->previousSibling) {
                $stack[] = [$child, false];
            }
        }

        $text = $this->clean(implode('', $parts));
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        $text = implode("\n", $lines);

        $truncated = $bytes > $byteLimit || mb_strlen($text) > $maxChars;

        return [mb_substr($text, 0, $maxChars), $truncated];
    }

    /** Removes invisible and control characters and collapses runs of spaces. Newlines stay. */
    private function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = preg_replace(self::INVISIBLE, '', $text) ?? '';
        $text = preg_replace('/[^\S\n]+/u', ' ', $text) ?? '';

        // Control characters other than the newline.
        return preg_replace('/[\x00-\x09\x0B-\x1F\x7F\x{0080}-\x{009F}]/u', '', $text) ?? '';
    }

    /** One line of cleaned text, capped. */
    private function line(string $text, int $max): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $this->clean($text)) ?? ''), 0, $max);
    }

    /**
     * @return list<string>
     */
    private function emailsIn(string $text): array
    {
        if (preg_match_all('/[A-Za-z0-9._%+-]{1,64}@(?:[A-Za-z0-9-]{1,63}\.){1,8}[A-Za-z]{2,24}/', $text, $m) === false) {
            return [];
        }

        return array_slice(array_map('strtolower', $m[0]), 0, 10);
    }

    /**
     * @return list<string>
     */
    private function phonesIn(string $text): array
    {
        $phones = [];
        if (preg_match_all('/(?<![\w.])\+?\(?\d[\d\s().\-]{7,18}\d(?!\w)/u', $text, $m) !== false) {
            foreach ($m[0] as $candidate) {
                // Free text is noisy (dates, prices): want an international
                // prefix or at least nine digits.
                $digits = preg_replace('/\D/', '', $candidate) ?? '';
                if (! str_starts_with(trim($candidate), '+') && strlen($digits) < 9) {
                    continue;
                }
                $phone = $this->phone($candidate);
                if ($phone !== null) {
                    $phones[] = $phone;
                }
                if (count($phones) >= 10) {
                    break;
                }
            }
        }

        return $phones;
    }

    private function phone(string $raw): ?string
    {
        $raw = trim($raw);
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if (strlen($digits) < 7 || strlen($digits) > 15) {
            return null;
        }

        return (str_starts_with($raw, '+') ? '+' : '').$digits;
    }

    private function firstAttribute(DOMXPath $xpath, string $query, string $attribute): string
    {
        $node = $xpath->query($query)?->item(0);

        return $node instanceof DOMElement ? trim($node->getAttribute($attribute)) : '';
    }
}
