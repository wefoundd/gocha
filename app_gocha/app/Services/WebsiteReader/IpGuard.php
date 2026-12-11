<?php

namespace App\Services\WebsiteReader;

/**
 * Decides whether an IP address is a public internet address the website
 * reader may connect to (3-04, docs/design/website-reader.md).
 *
 * IPv4 is a blocklist of every special-purpose range (RFC 6890 and later).
 * IPv6 is an allowlist: only global unicast 2000::/3, minus the special
 * ranges inside it. So IPv4-mapped (::ffff:a.b.c.d), IPv4-compatible, NAT64,
 * loopback, link-local, unique-local and multicast IPv6 are all refused
 * without having to be listed one by one.
 *
 * On top of that, `gocha.website_reader.blocked_addresses` (env
 * GOCHA_WEBSITE_READER_BLOCKED_IPS) lists the server's own public addresses,
 * IPs or CIDRs, IPv4 and IPv6: services that listen on the VPS's public
 * address must not be reachable through the reader either.
 */
final class IpGuard
{
    private const V4_BLOCKED = [
        '0.0.0.0/8',        // "this network", unspecified
        '10.0.0.0/8',       // private
        '100.64.0.0/10',    // carrier-grade NAT
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local, cloud metadata 169.254.169.254
        '172.16.0.0/12',    // private
        '192.0.0.0/24',     // IETF protocol assignments
        '192.0.2.0/24',     // documentation
        '192.88.99.0/24',   // 6to4 relay anycast (deprecated)
        '192.168.0.0/16',   // private
        '198.18.0.0/15',    // benchmarking
        '198.51.100.0/24',  // documentation
        '203.0.113.0/24',   // documentation
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved, and 255.255.255.255 broadcast
    ];

    private const V6_ALLOWED = '2000::/3';

    private const V6_BLOCKED = [
        '2001::/23',        // IETF protocol assignments: Teredo 2001::/32, ORCHID, benchmarking
        '2001:db8::/32',    // documentation
        '2002::/16',        // 6to4: embeds an IPv4 address
        '3fff::/20',        // documentation
    ];

    public static function isPublic(string $ip): bool
    {
        $binary = self::pack($ip);
        if ($binary === null) {
            return false;
        }

        if (self::isConfiguredBlocked($binary)) {
            return false;
        }

        if (strlen($binary) === 4) {
            foreach (self::V4_BLOCKED as $cidr) {
                if (self::inCidr($binary, $cidr)) {
                    return false;
                }
            }

            return true;
        }

        if (! self::inCidr($binary, self::V6_ALLOWED)) {
            return false;
        }
        foreach (self::V6_BLOCKED as $cidr) {
            if (self::inCidr($binary, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /** True when both strings are the same address, whatever their spelling. */
    public static function same(string $a, string $b): bool
    {
        $packedA = self::pack($a);

        return $packedA !== null && $packedA === self::pack($b);
    }

    public static function isIpv4(string $ip): bool
    {
        $binary = self::pack($ip);

        return $binary !== null && strlen($binary) === 4;
    }

    /** Canonical text form, or null when the string is not a plain IP address. */
    public static function canonical(string $ip): ?string
    {
        $binary = self::pack($ip);
        if ($binary === null) {
            return null;
        }
        $text = inet_ntop($binary);

        return $text === false ? null : $text;
    }

    /**
     * True when the address is in `blocked_addresses`. An entry that is not a
     * valid IP or CIDR blocks every address (fail closed): a typo must not
     * quietly leave the server's own address open.
     */
    private static function isConfiguredBlocked(string $binary): bool
    {
        foreach (self::configuredBlocklist() as $entry) {
            if (! self::isValidCidr($entry)) {
                return true;
            }
            if (self::inCidr($binary, $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> entries as "address/bits"
     */
    private static function configuredBlocklist(): array
    {
        // Plain PHPUnit tests run without the application container.
        if (! function_exists('app') || ! app()->bound('config')) {
            return [];
        }

        $entries = [];
        foreach ((array) config('gocha.website_reader.blocked_addresses', []) as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (! str_contains($entry, '/')) {
                $entry .= str_contains($entry, ':') ? '/128' : '/32';
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    private static function isValidCidr(string $cidr): bool
    {
        $parts = explode('/', $cidr);
        if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
            return false;
        }
        $binary = self::pack($parts[0]);
        if ($binary === null) {
            return false;
        }

        return (int) $parts[1] <= strlen($binary) * 8;
    }

    private static function pack(string $ip): ?string
    {
        // filter_var first: inet_pton alone accepts forms we do not want to
        // reason about. Anything that is not a strict address is refused.
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $binary = @inet_pton($ip);

        return $binary === false ? null : $binary;
    }

    private static function inCidr(string $binary, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $networkBinary = inet_pton($network);
        if ($networkBinary === false || strlen($networkBinary) !== strlen($binary)) {
            return false;
        }

        $bits = (int) $bits;
        $fullBytes = intdiv($bits, 8);
        if ($fullBytes > 0 && substr($binary, 0, $fullBytes) !== substr($networkBinary, 0, $fullBytes)) {
            return false;
        }

        $remaining = $bits % 8;
        if ($remaining === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($binary[$fullBytes]) & $mask) === (ord($networkBinary[$fullBytes]) & $mask);
    }
}
