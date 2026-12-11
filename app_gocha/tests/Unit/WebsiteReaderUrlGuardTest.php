<?php

namespace Tests\Unit;

use App\Services\WebsiteReader\IpGuard;
use App\Services\WebsiteReader\SafeUrl;
use App\Services\WebsiteReader\WebsiteReadException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The SSRF gate of the website reader (3-04): which addresses and which URL
 * spellings are refused. Every blocked class has a case here.
 */
class WebsiteReaderUrlGuardTest extends TestCase
{
    public static function blockedAddresses(): array
    {
        return [
            'unspecified v4' => ['0.0.0.0'],
            'this network' => ['0.1.2.3'],
            'private 10/8' => ['10.0.0.1'],
            'private 10/8 top' => ['10.255.255.255'],
            'cgnat start' => ['100.64.0.1'],
            'cgnat end' => ['100.127.255.254'],
            'loopback' => ['127.0.0.1'],
            'loopback other' => ['127.255.255.254'],
            'link-local' => ['169.254.1.1'],
            'cloud metadata' => ['169.254.169.254'],
            'private 172.16/12 start' => ['172.16.0.1'],
            'private 172.16/12 end' => ['172.31.255.255'],
            'ietf protocol' => ['192.0.0.1'],
            'documentation 1' => ['192.0.2.1'],
            '6to4 relay' => ['192.88.99.1'],
            'private 192.168/16' => ['192.168.1.1'],
            'benchmarking' => ['198.18.0.1'],
            'benchmarking end' => ['198.19.255.255'],
            'documentation 2' => ['198.51.100.1'],
            'documentation 3' => ['203.0.113.1'],
            'multicast' => ['224.0.0.1'],
            'multicast end' => ['239.255.255.255'],
            'reserved' => ['240.0.0.1'],
            'broadcast' => ['255.255.255.255'],
            'unspecified v6' => ['::'],
            'loopback v6' => ['::1'],
            'v4-mapped loopback' => ['::ffff:127.0.0.1'],
            'v4-mapped metadata' => ['::ffff:169.254.169.254'],
            'v4-mapped hex form' => ['::ffff:7f00:1'],
            'v4-mapped public' => ['::ffff:8.8.8.8'],
            'v4-compatible' => ['::127.0.0.1'],
            'nat64 of loopback' => ['64:ff9b::7f00:1'],
            'nat64 local' => ['64:ff9b:1::1'],
            'discard' => ['100::1'],
            'teredo' => ['2001::1'],
            'orchid' => ['2001:20::1'],
            'documentation v6' => ['2001:db8::1'],
            '6to4 of loopback' => ['2002:7f00:1::1'],
            'documentation v6 new' => ['3fff::1'],
            'unique local fc' => ['fc00::1'],
            'unique local fd' => ['fd12:3456:789a::1'],
            'link-local v6' => ['fe80::1'],
            'site-local v6' => ['fec0::1'],
            'multicast v6' => ['ff02::1'],
            'outside global unicast' => ['4000::1'],
            'not an address' => ['example.com'],
            'empty' => [''],
            'octal spelling' => ['0177.0.0.1'],
            'decimal spelling' => ['2130706433'],
            'hex spelling' => ['0x7f.0.0.1'],
            'zone id' => ['fe80::1%eth0'],
        ];
    }

    #[DataProvider('blockedAddresses')]
    public function test_non_public_addresses_are_refused(string $ip): void
    {
        $this->assertFalse(IpGuard::isPublic($ip));
    }

    public static function publicAddresses(): array
    {
        return [
            ['8.8.8.8'], ['1.1.1.1'], ['93.184.216.34'], ['100.63.255.255'], ['100.128.0.1'],
            ['172.15.255.255'], ['172.32.0.1'], ['169.253.255.255'], ['192.167.255.255'], ['223.255.255.255'],
            ['2606:4700:4700::1111'], ['2a00:1450:4001:81b::200e'], ['2001:4860:4860::8888'],
        ];
    }

    #[DataProvider('publicAddresses')]
    public function test_public_addresses_are_allowed(string $ip): void
    {
        $this->assertTrue(IpGuard::isPublic($ip));
    }

    public static function refusedUrls(): array
    {
        $r = WebsiteReadException::class;

        return [
            'ftp' => ['ftp://example.com/', $r::SCHEME_NOT_ALLOWED],
            'file' => ['file:///etc/passwd', $r::SCHEME_NOT_ALLOWED],
            'gopher' => ['gopher://example.com/', $r::SCHEME_NOT_ALLOWED],
            'javascript' => ['javascript:alert(1)', $r::SCHEME_NOT_ALLOWED],
            'data' => ['data:text/html,hi', $r::SCHEME_NOT_ALLOWED],
            'no scheme' => ['example.com', $r::INVALID_URL],
            'scheme without slashes' => ['http:example.com', $r::INVALID_URL],
            'empty' => ['', $r::INVALID_URL],
            'userinfo' => ['http://user:pass@example.com/', $r::USERINFO_NOT_ALLOWED],
            'userinfo user only' => ['http://user@example.com/', $r::USERINFO_NOT_ALLOWED],
            'userinfo hides the real host' => ['http://example.com@127.0.0.1/', $r::USERINFO_NOT_ALLOWED],
            'userinfo with port look' => ['http://example.com:80@127.0.0.1/', $r::USERINFO_NOT_ALLOWED],
            'encoded at sign' => ['http://example.com%40127.0.0.1/', $r::HOST_NOT_ALLOWED],
            'backslash' => ['http://example.com\\@127.0.0.1/', $r::INVALID_URL],
            'space' => ['http://example.com /', $r::INVALID_URL],
            'newline' => ["http://example.com/\nHost: internal", $r::INVALID_URL],
            'tab in host' => ["http://exa\tmple.com/", $r::INVALID_URL],
            'null byte' => ["http://example.com\0.internal/", $r::INVALID_URL],
            'port 8080' => ['http://example.com:8080/', $r::PORT_NOT_ALLOWED],
            'port 22' => ['http://example.com:22/', $r::PORT_NOT_ALLOWED],
            'port 6379' => ['http://example.com:6379/', $r::PORT_NOT_ALLOWED],
            'port 0' => ['http://example.com:0/', $r::PORT_NOT_ALLOWED],
            'port too long' => ['http://example.com:000080/', $r::INVALID_URL],
            'empty port' => ['http://example.com:/', $r::INVALID_URL],
            'loopback' => ['http://127.0.0.1/', $r::ADDRESS_BLOCKED],
            'metadata' => ['http://169.254.169.254/latest/meta-data/', $r::ADDRESS_BLOCKED],
            'private' => ['http://10.0.0.5/', $r::ADDRESS_BLOCKED],
            'private 192' => ['https://192.168.0.1/', $r::ADDRESS_BLOCKED],
            'unspecified' => ['http://0.0.0.0/', $r::ADDRESS_BLOCKED],
            'decimal ip' => ['http://2130706433/', $r::HOST_NOT_ALLOWED],
            'decimal metadata' => ['http://2852039166/', $r::HOST_NOT_ALLOWED],
            'octal ip' => ['http://0177.0.0.1/', $r::HOST_NOT_ALLOWED],
            'octal single' => ['http://017700000001/', $r::HOST_NOT_ALLOWED],
            'hex ip' => ['http://0x7f.0.0.1/', $r::HOST_NOT_ALLOWED],
            'hex single' => ['http://0x7f000001/', $r::HOST_NOT_ALLOWED],
            'hex metadata' => ['http://0xa9fea9fe/', $r::HOST_NOT_ALLOWED],
            'short ip' => ['http://127.1/', $r::HOST_NOT_ALLOWED],
            'three part ip' => ['http://10.0.1/', $r::HOST_NOT_ALLOWED],
            'mixed radix' => ['http://0x7f.1/', $r::HOST_NOT_ALLOWED],
            'zero' => ['http://0/', $r::HOST_NOT_ALLOWED],
            'ip with trailing dot' => ['http://127.0.0.1./', $r::ADDRESS_BLOCKED],
            'percent encoded ip' => ['http://%31%32%37.0.0.1/', $r::HOST_NOT_ALLOWED],
            'full-width digits' => ['http://１２７.０.０.１/', $r::ADDRESS_BLOCKED],
            'ideographic dots' => ['http://127。0。0。1/', $r::ADDRESS_BLOCKED],
            'circled digits' => ['http://①②⑦.⓪.⓪.①/', $r::ADDRESS_BLOCKED],
            'v6 loopback' => ['http://[::1]/', $r::ADDRESS_BLOCKED],
            'v6 unspecified' => ['http://[::]/', $r::ADDRESS_BLOCKED],
            'v6 mapped loopback' => ['http://[::ffff:127.0.0.1]/', $r::ADDRESS_BLOCKED],
            'v6 mapped hex' => ['http://[::ffff:7f00:1]/', $r::ADDRESS_BLOCKED],
            'v6 mapped metadata' => ['http://[::ffff:a9fe:a9fe]/', $r::ADDRESS_BLOCKED],
            'v6 expanded loopback' => ['http://[0:0:0:0:0:0:0:1]/', $r::ADDRESS_BLOCKED],
            'v6 unique local' => ['http://[fd00::1]/', $r::ADDRESS_BLOCKED],
            'v6 link-local' => ['http://[fe80::1]/', $r::ADDRESS_BLOCKED],
            'v6 zone id' => ['http://[fe80::1%25eth0]/', $r::HOST_NOT_ALLOWED],
            'v6 nat64' => ['http://[64:ff9b::7f00:1]/', $r::ADDRESS_BLOCKED],
            'v6 6to4' => ['http://[2002:7f00:1::]/', $r::ADDRESS_BLOCKED],
            'v4 in brackets' => ['http://[127.0.0.1]/', $r::HOST_NOT_ALLOWED],
            'bracket junk' => ['http://[::1]evil.com/', $r::HOST_NOT_ALLOWED],
            'localhost' => ['http://localhost/', $r::HOST_NOT_ALLOWED],
            'localhost upper' => ['http://LOCALHOST/', $r::HOST_NOT_ALLOWED],
            'localhost subdomain' => ['http://app.localhost/', $r::HOST_NOT_ALLOWED],
            'single label' => ['http://intranet/', $r::HOST_NOT_ALLOWED],
            'dot local' => ['http://printer.local/', $r::HOST_NOT_ALLOWED],
            'dot internal' => ['http://metadata.google.internal/', $r::HOST_NOT_ALLOWED],
            'dot arpa' => ['http://1.0.0.127.in-addr.arpa/', $r::HOST_NOT_ALLOWED],
            'underscore' => ['http://a_b.example.com/', $r::HOST_NOT_ALLOWED],
            'empty label' => ['http://example..com/', $r::HOST_NOT_ALLOWED],
            'no host' => ['http:///path', $r::INVALID_URL],
            'too long' => ['http://example.com/'.str_repeat('a', 2100), $r::INVALID_URL],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function test_unsafe_urls_are_refused(string $url, string $reason): void
    {
        try {
            SafeUrl::parse($url);
            $this->fail('Accepted: '.$url);
        } catch (WebsiteReadException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function test_safe_urls_are_rebuilt_from_their_checked_parts(): void
    {
        $this->assertSame('https://example.com/', (string) SafeUrl::parse('HTTPS://Example.COM'));
        $this->assertSame('https://example.com/', (string) SafeUrl::parse('https://example.com:443/#top'));
        $this->assertSame('http://example.com/', (string) SafeUrl::parse('http://example.com:80'));
        $this->assertSame('http://example.com:443/', (string) SafeUrl::parse('http://example.com:443/'));
        $this->assertSame('https://example.com/menu?x=1', (string) SafeUrl::parse('https://example.com./a/../menu?x=1#frag'));
        $this->assertSame('https://example.com/caf%C3%A9', (string) SafeUrl::parse('https://example.com/café'));
        $this->assertSame('https://xn--mnchen-3ya.de/', (string) SafeUrl::parse('https://münchen.de/'));
        $this->assertSame('http://93.184.216.34/', (string) SafeUrl::parse('http://93.184.216.34/'));
        $this->assertSame('http://[2606:4700:4700::1111]/', (string) SafeUrl::parse('http://[2606:4700:4700:0:0:0:0:1111]/'));

        $url = SafeUrl::parse('https://www.example.com/menu');
        $this->assertSame('example.com', $url->siteKey());
        $this->assertSame('https://www.example.com', $url->origin());
    }

    public function test_a_redirect_or_link_target_goes_through_the_same_rules(): void
    {
        $base = SafeUrl::parse('https://example.com/a/b');

        $this->assertSame('https://example.com/a/menu', (string) $base->resolve('menu'));
        $this->assertSame('https://example.com/menu', (string) $base->resolve('/menu'));
        $this->assertSame('https://other.example.org/x', (string) $base->resolve('//other.example.org/x'));
        $this->assertSame('https://example.com/our%20menu', (string) $base->resolve('/our menu'));

        foreach ([
            'http://127.0.0.1/', '//169.254.169.254/latest', 'http://[::1]/', 'file:///etc/passwd',
            'http://2130706433/', 'https://user:pw@example.com/', 'http://example.com:8080/',
            'javascript:alert(1)', '\\\\127.0.0.1\\x', 'http://localhost/',
        ] as $target) {
            try {
                $base->resolve($target);
                $this->fail('Accepted: '.$target);
            } catch (WebsiteReadException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
