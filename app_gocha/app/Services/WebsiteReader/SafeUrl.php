<?php

namespace App\Services\WebsiteReader;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Throwable;

/**
 * A URL the website reader is willing to request (3-04). The only way to get
 * one is parse(), which is strict on purpose: it has its own small parser so
 * that what we validate and what we later hand to cURL are the same string,
 * rebuilt from the validated parts.
 *
 * This is the syntax gate only. The address gate (DNS, IpGuard, pinning) is
 * in SafeFetcher and runs for every request, redirects included.
 */
final class SafeUrl
{
    public const MAX_LENGTH = 2048;

    private const ALLOWED_PORTS = [80, 443];

    /** Special-use and internal-only top-level names (RFC 6761, RFC 6762, RFC 8375 and common intranet names). */
    private const BLOCKED_TLDS = [
        'localhost', 'local', 'localdomain', 'internal', 'intranet', 'lan', 'home', 'corp',
        'private', 'arpa', 'onion', 'test', 'invalid', 'example', 'alt',
    ];

    private function __construct(
        public readonly string $scheme,
        /** Lowercase ASCII host; an IPv6 literal keeps its brackets. */
        public readonly string $host,
        public readonly int $port,
        /** Always starts with "/"; no fragment. */
        public readonly string $pathAndQuery,
        /** Set when the host is an IP literal (already checked as public). */
        public readonly ?string $ipLiteral,
    ) {}

    /**
     * @throws WebsiteReadException
     */
    public static function parse(string $raw): self
    {
        $raw = trim($raw, ' ');
        if ($raw === '' || strlen($raw) > self::MAX_LENGTH) {
            throw new WebsiteReadException(WebsiteReadException::INVALID_URL);
        }
        // No spaces, control bytes or backslashes anywhere: parsers disagree on them.
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $raw) === 1) {
            throw new WebsiteReadException(WebsiteReadException::INVALID_URL);
        }

        if (preg_match('~^([a-z][a-z0-9+.\-]*):(.*)$~is', $raw, $m) !== 1) {
            throw new WebsiteReadException(WebsiteReadException::INVALID_URL);
        }
        $scheme = strtolower($m[1]);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new WebsiteReadException(WebsiteReadException::SCHEME_NOT_ALLOWED);
        }
        if (! str_starts_with($m[2], '//')) {
            throw new WebsiteReadException(WebsiteReadException::INVALID_URL);
        }

        $rest = substr($m[2], 2);
        $authorityLength = strcspn($rest, '/?#');
        $authority = substr($rest, 0, $authorityLength);
        $tail = substr($rest, $authorityLength);

        if ($authority === '') {
            throw new WebsiteReadException(WebsiteReadException::INVALID_URL);
        }
        if (str_contains($authority, '@')) {
            throw new WebsiteReadException(WebsiteReadException::USERINFO_NOT_ALLOWED);
        }

        [$hostPart, $portPart, $bracketed] = self::splitAuthority($authority);

        $port = $scheme === 'https' ? 443 : 80;
        if ($portPart !== null) {
            $port = (int) $portPart;
            if (! in_array($port, self::ALLOWED_PORTS, true)) {
                throw new WebsiteReadException(WebsiteReadException::PORT_NOT_ALLOWED);
            }
        }

        if ($bracketed) {
            $ip = IpGuard::canonical($hostPart);
            if ($ip === null || IpGuard::isIpv4($ip)) {
                throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
            }
            if (! IpGuard::isPublic($ip)) {
                throw new WebsiteReadException(WebsiteReadException::ADDRESS_BLOCKED);
            }

            return new self($scheme, '['.$ip.']', $port, self::cleanTail($tail), $ip);
        }

        $host = self::asciiHost($hostPart);

        // A strict dotted quad is the only IPv4 spelling accepted.
        if (preg_match('/^(?:(?:0|[1-9]\d{0,2})\.){3}(?:0|[1-9]\d{0,2})$/', $host) === 1) {
            if (IpGuard::canonical($host) === null) {
                throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
            }
            if (! IpGuard::isPublic($host)) {
                throw new WebsiteReadException(WebsiteReadException::ADDRESS_BLOCKED);
            }

            return new self($scheme, $host, $port, self::cleanTail($tail), $host);
        }

        self::assertHostname($host);

        return new self($scheme, $host, $port, self::cleanTail($tail), null);
    }

    /**
     * Resolves a Location header or an href against this URL. The result goes
     * through parse() again, so every rule applies to it.
     *
     * @throws WebsiteReadException
     */
    public function resolve(string $reference): self
    {
        // What a browser does before parsing: drop tabs and newlines, trim, encode spaces.
        $reference = str_replace(["\t", "\r", "\n"], '', $reference);
        $reference = str_replace(' ', '%20', trim($reference, ' '));
        if ($reference === '' || strlen($reference) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7F\\\\]/', $reference) === 1) {
            throw new WebsiteReadException(WebsiteReadException::INVALID_URL);
        }

        try {
            $resolved = (string) UriResolver::resolve(new Uri((string) $this), new Uri($reference));
        } catch (Throwable) {
            throw new WebsiteReadException(WebsiteReadException::INVALID_URL);
        }

        return self::parse($resolved);
    }

    /** scheme://host[:port], the unit robots.txt applies to. */
    public function origin(): string
    {
        $defaultPort = $this->scheme === 'https' ? 443 : 80;

        return $this->scheme.'://'.$this->host.($this->port === $defaultPort ? '' : ':'.$this->port);
    }

    /** Host without a leading "www.": two URLs are "same site" when this matches. */
    public function siteKey(): string
    {
        return str_starts_with($this->host, 'www.') ? substr($this->host, 4) : $this->host;
    }

    public function path(): string
    {
        $q = strpos($this->pathAndQuery, '?');

        return $q === false ? $this->pathAndQuery : substr($this->pathAndQuery, 0, $q);
    }

    public function __toString(): string
    {
        return $this->origin().$this->pathAndQuery;
    }

    /**
     * @return array{0: string, 1: ?string, 2: bool} host, port digits, bracketed
     */
    private static function splitAuthority(string $authority): array
    {
        if ($authority[0] === '[') {
            if (preg_match('/^\[([0-9a-fA-F:.]+)\](?::(\d{1,5}))?$/', $authority, $m) !== 1) {
                throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
            }

            return [$m[1], $m[2] ?? null, true];
        }

        // The host may still be Unicode here; asciiHost() and assertHostname() check it.
        if (preg_match('/^([^:\[\]]+)(?::([0-9]{1,5}))?$/', $authority, $m) !== 1) {
            throw new WebsiteReadException(WebsiteReadException::INVALID_URL);
        }

        return [$m[1], $m[2] ?? null, false];
    }

    private static function asciiHost(string $host): string
    {
        if (preg_match('/[^\x21-\x7E]/', $host) === 1) {
            // Unicode host: map it the way browsers do (UTS 46). This also
            // folds full-width digits and ideographic dots to plain ASCII,
            // so "１２７。０。０。１" is seen as 127.0.0.1 below.
            if (! function_exists('idn_to_ascii')) {
                throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
            }
            $ascii = @idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if (! is_string($ascii) || $ascii === '') {
                throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
            }
            $host = $ascii;
        }

        $host = strtolower($host);

        return str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
    }

    private static function assertHostname(string $host): void
    {
        if ($host === '' || strlen($host) > 253) {
            throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
        }

        $labels = explode('.', $host);
        // A public site has a dot. Single-label names are intranet names.
        if (count($labels) < 2) {
            throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
        }
        foreach ($labels as $label) {
            // Letters, digits and inner hyphens only: no "%", "_" or anything a
            // second parser could read differently.
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label) !== 1) {
                throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
            }
        }

        $tld = $labels[count($labels) - 1];
        // A host that ends in a number is an IPv4 address to browsers and to
        // cURL: decimal (2130706433), octal (0177.0.0.1), hex (0x7f.0.0.1) or
        // short (127.1). Only the strict dotted quad handled above is allowed.
        if (preg_match('/^(?:\d+|0x[0-9a-f]*)$/', $tld) === 1) {
            throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
        }
        if (in_array($tld, self::BLOCKED_TLDS, true)) {
            throw new WebsiteReadException(WebsiteReadException::HOST_NOT_ALLOWED);
        }
    }

    private static function cleanTail(string $tail): string
    {
        $hash = strpos($tail, '#');
        if ($hash !== false) {
            $tail = substr($tail, 0, $hash);
        }

        $q = strpos($tail, '?');
        $path = $q === false ? $tail : substr($tail, 0, $q);
        $query = $q === false ? null : substr($tail, $q + 1);

        // cURL removes dot segments before sending; do the same so robots.txt
        // is checked against the path that is really requested.
        $path = UriResolver::removeDotSegments($path === '' ? '/' : $path);
        if ($path === '' || $path[0] !== '/') {
            $path = '/'.$path;
        }

        $encode = static function (string $value, string $extra): string {
            // A "%" that does not start an escape is encoded too.
            $value = preg_replace('/%(?![0-9A-Fa-f]{2})/', '%25', $value) ?? '';

            return preg_replace_callback(
                '~[^A-Za-z0-9\-._\~!$&\'()*+,;=:@/%'.$extra.']~',
                static fn (array $m): string => rawurlencode($m[0]),
                $value,
            ) ?? '';
        };

        return $encode($path, '').($query === null ? '' : '?'.$encode($query, '?'));
    }
}
