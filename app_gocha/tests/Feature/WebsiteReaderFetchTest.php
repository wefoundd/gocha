<?php

namespace Tests\Feature;

use App\Services\WebsiteReader\CappedSink;
use App\Services\WebsiteReader\FetchBudget;
use App\Services\WebsiteReader\HtmlExtractor;
use App\Services\WebsiteReader\IpGuard;
use App\Services\WebsiteReader\RobotsRules;
use App\Services\WebsiteReader\SafeFetcher;
use App\Services\WebsiteReader\SafeUrl;
use App\Services\WebsiteReader\WebsiteReader;
use App\Services\WebsiteReader\WebsiteReadException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeWebsite;
use Tests\TestCase;

/**
 * The website reader against a fake internet (3-04): address checks and
 * pinning, redirect re-checking, the size cap, robots.txt and extraction.
 * Nothing here touches the network.
 */
class WebsiteReaderFetchTest extends TestCase
{
    private FakeWebsite $web;

    protected function setUp(): void
    {
        parent::setUp();
        config(['gocha.website_reader.page_delay_ms' => 0]);
        $this->web = new FakeWebsite;
    }

    private function fetch(string $url, int $maxBytes = 100_000, bool $htmlOnly = true, ?FetchBudget $budget = null)
    {
        return (new SafeFetcher($this->web, $this->web))
            ->fetch(SafeUrl::parse($url), $budget ?? new FetchBudget(16, 45), $maxBytes, $htmlOnly);
    }

    private function assertRefused(string $reason, callable $run): void
    {
        try {
            $run();
            $this->fail('Expected refusal: '.$reason);
        } catch (WebsiteReadException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    private function read(string $url): array
    {
        return (new WebsiteReader(new SafeFetcher($this->web, $this->web), new HtmlExtractor))->read($url);
    }

    // ---- address check and pinning ----

    public function test_a_public_site_is_fetched_pinned_to_the_checked_address(): void
    {
        $this->web->host('shop.example.org', '93.184.216.34')->page('https://shop.example.org/', '<p>Hello</p>');

        $response = $this->fetch('https://shop.example.org/');

        $this->assertSame(200, $response->status);
        $this->assertSame('<p>Hello</p>', $response->body);
        $this->assertSame('shop.example.org:443:93.184.216.34', $this->web->pinFor('https://shop.example.org/'));

        $options = $this->web->options[0];
        $this->assertSame('', $options['proxy'], 'Environment proxies must be off.');
        $this->assertFalse($options['allow_redirects']);
        $this->assertTrue($options['verify']);
        $this->assertSame(['http', 'https'], $options['protocols']);
        $this->assertTrue($options['curl'][CURLOPT_FRESH_CONNECT]);
        $this->assertSame('GochaBot/1.0 (+https://gocha.ai)', $options['_user_agent']);
        $this->assertLessThanOrEqual(10, $options['timeout']);
        $this->assertLessThanOrEqual(5, $options['connect_timeout']);
    }

    public function test_an_ipv6_only_site_is_pinned_in_brackets(): void
    {
        $this->web->host('v6.example.org', '2606:4700:4700::1111')->page('http://v6.example.org/', 'ok');

        $this->fetch('http://v6.example.org/');

        $this->assertSame('v6.example.org:80:[2606:4700:4700::1111]', $this->web->pinFor('http://v6.example.org/'));
    }

    public static function internalAnswers(): array
    {
        return [
            'loopback' => [['127.0.0.1']],
            'private' => [['10.1.2.3']],
            'metadata' => [['169.254.169.254']],
            'cgnat' => [['100.64.0.9']],
            'v6 loopback' => [['::1']],
            'v6 mapped' => [['::ffff:10.0.0.1']],
            'v6 unique local' => [['fd00::5']],
            'public and private mixed' => [['93.184.216.34', '192.168.1.10']],
            'public v4, internal v6' => [['93.184.216.34', 'fe80::1']],
            'garbage' => [['not-an-ip']],
        ];
    }

    #[DataProvider('internalAnswers')]
    public function test_a_host_that_resolves_to_an_internal_address_is_never_requested(array $answer): void
    {
        $this->web->host('evil.example.org', $answer)->page('http://evil.example.org/', 'secret');

        $this->assertRefused(WebsiteReadException::ADDRESS_BLOCKED, fn () => $this->fetch('http://evil.example.org/'));
        $this->assertSame([], $this->web->requested);
    }

    public function test_a_host_that_does_not_resolve_fails_without_a_request(): void
    {
        $this->assertRefused(WebsiteReadException::DNS_FAILED, fn () => $this->fetch('http://nowhere.example.org/'));
        $this->assertSame([], $this->web->requested);
    }

    public function test_dns_rebinding_cannot_move_the_connection(): void
    {
        // First answer public (passes the check), every later answer internal.
        $this->web->host('rebind.example.org', '93.184.216.34', '127.0.0.1')
            ->page('http://rebind.example.org/', 'ok');

        $this->fetch('http://rebind.example.org/');

        // One lookup, and the connection is pinned to its answer: cURL does no lookup of its own.
        $this->assertSame(['rebind.example.org'], $this->web->lookups);
        $this->assertSame('rebind.example.org:80:93.184.216.34', $this->web->pinFor('http://rebind.example.org/'));

        // The next request looks the name up again, gets the internal answer and is refused.
        $this->assertRefused(WebsiteReadException::ADDRESS_BLOCKED, fn () => $this->fetch('http://rebind.example.org/'));
        $this->assertCount(1, $this->web->requested);
    }

    // ---- DNS: deadline, one lookup per host, the server's own address ----

    public function test_no_dns_lookup_starts_once_the_read_is_out_of_time(): void
    {
        // Under a second left: a lookup is not under our timeout, so none may start.
        $this->web->host('slow.example.org', '93.184.216.34')->page('http://slow.example.org/', 'ok');

        $this->assertRefused(
            WebsiteReadException::BUDGET_EXCEEDED,
            fn () => $this->fetch('http://slow.example.org/', budget: new FetchBudget(16, 0.5))
        );
        $this->assertSame([], $this->web->lookups);
        $this->assertSame([], $this->web->requested);
    }

    public function test_a_redirect_to_a_new_host_is_not_looked_up_after_the_deadline(): void
    {
        $budget = new FetchBudget(16, 45);
        $this->web->host('example.org', '93.184.216.34')->host('late.example.org', '93.184.216.35')
            ->redirect('http://example.org/', 'http://late.example.org/')
            ->page('http://late.example.org/', 'ok');
        // The first server is slow: by the time its redirect arrives, the read is out of time.
        $this->web->onRequest = static function () use ($budget): void {
            (new \ReflectionProperty(FetchBudget::class, 'deadline'))->setValue($budget, microtime(true) + 0.5);
        };

        $this->assertRefused(
            WebsiteReadException::BUDGET_EXCEEDED,
            fn () => $this->fetch('http://example.org/', budget: $budget)
        );
        $this->assertSame(['example.org'], $this->web->lookups);
        $this->assertSame(['http://example.org/'], $this->web->requested);
    }

    public function test_each_host_is_resolved_once_per_read(): void
    {
        $robots = ['Content-Type' => 'text/plain'];
        $this->web->host('example.org', '93.184.216.34')->host('www.example.org', '93.184.216.35')
            ->page('https://example.org/robots.txt', "User-agent: *\nAllow: /\n", 200, $robots)
            ->redirect('https://example.org/', 'https://www.example.org/')
            ->page('https://www.example.org/robots.txt', "User-agent: *\nAllow: /\n", 200, $robots)
            ->page('https://www.example.org/', '<a href="/menu">Menu</a><a href="/contact">Contact</a><p>Home</p>')
            ->redirect('https://www.example.org/menu', 'https://www.example.org/menu/')
            ->page('https://www.example.org/menu/', '<p>Menu</p>')
            ->page('https://www.example.org/contact', '<p>Contact</p>');

        $result = $this->read('https://example.org/');

        $this->assertSame(['home', 'menu', 'contact'], array_column($result['pages'], 'kind'));
        // The robots check, robots.txt, the page and every redirect to the same host share one lookup.
        $this->assertSame(['example.org', 'www.example.org'], $this->web->lookups);
        $this->assertCount(7, $this->web->requested);
        foreach ($this->web->requested as $url) {
            $this->assertSame(
                str_contains($url, '://www.') ? 'www.example.org:443:93.184.216.35' : 'example.org:443:93.184.216.34',
                $this->web->pinFor($url),
                $url
            );
        }
    }

    public static function ownServerAddresses(): array
    {
        return [
            'v4 single address' => ['212.47.68.106', true],
            'v4 next address' => ['212.47.68.107', false],
            'v4 in CIDR' => ['198.100.7.200', true],
            'v4 outside CIDR' => ['198.100.8.1', false],
            'v6 single address' => ['2a02:c207:2001:2345::1', true],
            'v6 same address, other spelling' => ['2a02:c207:2001:2345:0:0:0:1', true],
            'v6 in CIDR' => ['2a02:c207:2001:9999:abcd::7', true],
            'v6 outside CIDR' => ['2a02:c207:2002::1', false],
        ];
    }

    #[DataProvider('ownServerAddresses')]
    public function test_the_servers_own_addresses_are_refused(string $ip, bool $blocked): void
    {
        config(['gocha.website_reader.blocked_addresses' => [
            '212.47.68.106', '198.100.7.0/24', '2a02:c207:2001:2345::1', '2a02:c207:2001:9999::/64',
        ]]);

        $this->assertSame(! $blocked, IpGuard::isPublic($ip));

        $this->web->host('own.example.org', $ip)->page('http://own.example.org/', 'ok');
        if ($blocked) {
            $this->assertRefused(WebsiteReadException::ADDRESS_BLOCKED, fn () => $this->fetch('http://own.example.org/'));
            $this->assertSame([], $this->web->requested);
        } else {
            $this->assertSame(200, $this->fetch('http://own.example.org/')->status);
        }
    }

    public function test_the_servers_own_address_is_refused_as_a_literal_too(): void
    {
        config(['gocha.website_reader.blocked_addresses' => ['212.47.68.106', '2a02:c207::/32']]);

        $this->assertRefused(WebsiteReadException::ADDRESS_BLOCKED, fn () => SafeUrl::parse('http://212.47.68.106/'));
        $this->assertRefused(WebsiteReadException::ADDRESS_BLOCKED, fn () => SafeUrl::parse('http://[2a02:c207::1]/'));
        $this->assertSame('212.47.68.107', SafeUrl::parse('http://212.47.68.107/')->ipLiteral);
    }

    public function test_a_malformed_blocked_address_entry_blocks_everything(): void
    {
        config(['gocha.website_reader.blocked_addresses' => ['212.47.68.106/33']]);
        $this->assertFalse(IpGuard::isPublic('93.184.216.34'));

        config(['gocha.website_reader.blocked_addresses' => ['not-an-ip']]);
        $this->assertFalse(IpGuard::isPublic('2606:4700:4700::1111'));

        config(['gocha.website_reader.blocked_addresses' => []]);
        $this->assertTrue(IpGuard::isPublic('93.184.216.34'));
    }

    // ---- redirects ----

    public function test_a_redirect_to_a_public_host_is_followed_and_pinned_again(): void
    {
        $this->web->host('example.org', '93.184.216.34')->host('www.example.org', '93.184.216.35')
            ->redirect('http://example.org/', 'https://www.example.org/home', 301)
            ->page('https://www.example.org/home', 'home');

        $response = $this->fetch('http://example.org/');

        $this->assertSame('https://www.example.org/home', (string) $response->url);
        $this->assertSame('home', $response->body);
        $this->assertSame('www.example.org:443:93.184.216.35', $this->web->pinFor('https://www.example.org/home'));
    }

    public static function unsafeRedirects(): array
    {
        $r = WebsiteReadException::class;

        return [
            'loopback literal' => ['http://127.0.0.1/admin', $r::ADDRESS_BLOCKED],
            'metadata literal' => ['http://169.254.169.254/latest/meta-data/', $r::ADDRESS_BLOCKED],
            'v6 loopback' => ['http://[::1]/', $r::ADDRESS_BLOCKED],
            'v6 mapped' => ['http://[::ffff:127.0.0.1]/', $r::ADDRESS_BLOCKED],
            'decimal ip' => ['http://2130706433/', $r::HOST_NOT_ALLOWED],
            'localhost' => ['http://localhost/', $r::HOST_NOT_ALLOWED],
            'host resolving to internal' => ['http://internal.example.org/', $r::ADDRESS_BLOCKED],
            'other port' => ['http://example.org:8080/', $r::PORT_NOT_ALLOWED],
            'redis port' => ['http://example.org:6379/', $r::PORT_NOT_ALLOWED],
            'file scheme' => ['file:///etc/passwd', $r::SCHEME_NOT_ALLOWED],
            'gopher scheme' => ['gopher://example.org/_x', $r::SCHEME_NOT_ALLOWED],
            'userinfo' => ['http://a:b@example.org/', $r::USERINFO_NOT_ALLOWED],
            'scheme-relative internal' => ['//10.0.0.1/', $r::ADDRESS_BLOCKED],
            'backslashes' => ['\\\\127.0.0.1\\', $r::BAD_REDIRECT],
            'empty' => ['', $r::BAD_REDIRECT],
        ];
    }

    #[DataProvider('unsafeRedirects')]
    public function test_every_redirect_hop_is_checked_again(string $location, string $reason): void
    {
        $this->web->host('example.org', '93.184.216.34')->host('internal.example.org', '10.0.0.7')
            ->redirect('http://example.org/', $location)
            ->page('http://127.0.0.1/admin', 'secret')
            ->page('http://internal.example.org/', 'secret');

        $this->assertRefused($reason, fn () => $this->fetch('http://example.org/'));
        // Only the first, public URL was ever requested.
        $this->assertSame(['http://example.org/'], $this->web->requested);
    }

    public function test_a_second_hop_is_checked_too(): void
    {
        $this->web->host('example.org', '93.184.216.34')->host('b.example.org', '93.184.216.35')
            ->redirect('http://example.org/', 'http://b.example.org/')
            ->redirect('http://b.example.org/', 'http://192.168.0.1/router');

        $this->assertRefused(WebsiteReadException::ADDRESS_BLOCKED, fn () => $this->fetch('http://example.org/'));
        $this->assertSame(['http://example.org/', 'http://b.example.org/'], $this->web->requested);
    }

    public function test_redirects_stop_after_the_maximum(): void
    {
        $this->web->host('example.org', '93.184.216.34');
        foreach (range(0, 9) as $i) {
            $this->web->redirect('http://example.org/'.($i === 0 ? '' : $i), '/'.($i + 1));
        }

        $this->assertRefused(WebsiteReadException::TOO_MANY_REDIRECTS, fn () => $this->fetch('http://example.org/'));
        // The first request plus three redirects.
        $this->assertCount(4, $this->web->requested);
    }

    public function test_the_request_budget_counts_every_hop(): void
    {
        $this->web->host('example.org', '93.184.216.34')
            ->redirect('http://example.org/', '/1')->redirect('http://example.org/1', '/2')->page('http://example.org/2', 'x');

        $this->assertRefused(
            WebsiteReadException::BUDGET_EXCEEDED,
            fn () => $this->fetch('http://example.org/', budget: new FetchBudget(2, 45)),
        );
        $this->assertCount(2, $this->web->requested);
    }

    // ---- size cap and content type ----

    public function test_a_response_is_cut_off_at_the_cap_while_it_streams(): void
    {
        $this->web->host('big.example.org', '93.184.216.34')
            ->page('http://big.example.org/', str_repeat('A', 5_000_000));

        $response = $this->fetch('http://big.example.org/', maxBytes: 20_000);

        $this->assertTrue($response->truncated);
        $this->assertSame(20_000, strlen($response->body));
        // The transfer was aborted at the chunk that crossed the cap, not after 5 MB.
        $this->assertLessThanOrEqual(20_000 + 8192, $this->web->bytesServed);
    }

    public function test_the_sink_keeps_no_more_than_the_cap_over_many_writes(): void
    {
        $sink = new CappedSink(10);

        $this->assertSame(6, $sink->write('abcdef'));
        $this->assertFalse($sink->overflowed());
        $this->assertSame(4, $sink->write('ghijkl'), 'A short count is what makes cURL abort.');
        $this->assertTrue($sink->overflowed());
        $this->assertSame(0, $sink->write('more'));
        $this->assertSame('abcdefghij', $sink->kept());
    }

    public function test_only_html_is_downloaded(): void
    {
        $this->web->host('example.org', '93.184.216.34')
            ->page('http://example.org/file.pdf', str_repeat('%PDF', 10_000), 200, ['Content-Type' => 'application/pdf'])
            ->page('http://example.org/data', '{"a":1}', 200, ['Content-Type' => 'application/json'])
            ->page('http://example.org/xhtml', '<p>x</p>', 200, ['Content-Type' => 'application/xhtml+xml']);

        $this->assertRefused(WebsiteReadException::NOT_HTML, fn () => $this->fetch('http://example.org/file.pdf'));
        $this->assertSame(0, $this->web->bytesServed, 'Refused on the headers, before the body.');
        $this->assertRefused(WebsiteReadException::NOT_HTML, fn () => $this->fetch('http://example.org/data'));
        $this->assertSame(200, $this->fetch('http://example.org/xhtml')->status);
    }

    // ---- robots.txt ----

    public function test_robots_rules_follow_rfc_9309(): void
    {
        $rules = RobotsRules::parse(<<<'TXT'
            # comment
            User-agent: *
            Disallow: /private/
            Disallow: /*.pdf$
            Allow: /private/menu
            Crawl-delay: 10

            User-agent: OtherBot
            Disallow: /
            TXT, 'gochabot');

        $this->assertTrue($rules->isAllowed('/'));
        $this->assertTrue($rules->isAllowed('/menu'));
        $this->assertFalse($rules->isAllowed('/private/x'));
        $this->assertTrue($rules->isAllowed('/private/menu'), 'The longest match wins.');
        $this->assertFalse($rules->isAllowed('/files/a.pdf'));
        $this->assertTrue($rules->isAllowed('/files/a.pdf?x=1'), '"$" anchors the end.');
        $this->assertTrue($rules->isAllowed('/robots.txt'));
    }

    public function test_a_group_for_our_own_agent_replaces_the_star_group(): void
    {
        $rules = RobotsRules::parse("User-agent: *\nDisallow: /\n\nUser-agent: GochaBot\nDisallow: /admin\n", 'gochabot');
        $this->assertTrue($rules->isAllowed('/menu'));
        $this->assertFalse($rules->isAllowed('/admin/x'));

        $blocked = RobotsRules::parse("User-agent: *\nAllow: /\n\nUser-agent: gochabot/1.0\nUser-agent: x\nDisallow: /\n", 'gochabot');
        $this->assertFalse($blocked->isAllowed('/menu'));

        $empty = RobotsRules::parse("User-agent: *\nDisallow:\n", 'gochabot');
        $this->assertTrue($empty->isAllowed('/anything'));

        $tie = RobotsRules::parse("User-agent: *\nDisallow: /a\nAllow: /a\n", 'gochabot');
        $this->assertTrue($tie->isAllowed('/a'), 'Allow wins a tie.');
    }

    public function test_a_page_disallowed_by_robots_is_not_requested(): void
    {
        $this->web->host('example.org', '93.184.216.34')
            ->page('http://example.org/robots.txt', "User-agent: *\nDisallow: /\n", 200, ['Content-Type' => 'text/plain'])
            ->page('http://example.org/', '<p>home</p>');

        $this->assertRefused(WebsiteReadException::ROBOTS_DISALLOWED, fn () => $this->read('http://example.org/'));
        $this->assertSame(['http://example.org/robots.txt'], $this->web->requested);
    }

    public function test_a_missing_robots_file_allows_everything(): void
    {
        $this->web->host('example.org', '93.184.216.34')->page('http://example.org/', '<p>home</p>');

        $result = $this->read('http://example.org/');

        $this->assertSame(RobotsRules::POLICY_UNAVAILABLE_ALLOW_ALL, $result['robotsPolicy']);
        $this->assertSame('home', $result['pages'][0]['text']);
    }

    public static function unreachableRobots(): array
    {
        return ['server error' => [503], 'rate limited' => [429]];
    }

    #[DataProvider('unreachableRobots')]
    public function test_an_unreachable_robots_file_allows_nothing(int $status): void
    {
        $this->web->host('example.org', '93.184.216.34')
            ->page('http://example.org/robots.txt', 'oops', $status)
            ->page('http://example.org/', '<p>home</p>');

        $this->assertRefused(WebsiteReadException::ROBOTS_UNREACHABLE, fn () => $this->read('http://example.org/'));
        $this->assertNotContains('http://example.org/', $this->web->requested);
    }

    public function test_a_robots_file_that_redirects_to_an_internal_address_allows_nothing(): void
    {
        $this->web->host('example.org', '93.184.216.34')
            ->redirect('http://example.org/robots.txt', 'http://127.0.0.1/robots.txt')
            ->page('http://example.org/', '<p>home</p>');

        $this->assertRefused(WebsiteReadException::ROBOTS_UNREACHABLE, fn () => $this->read('http://example.org/'));
        $this->assertSame(['http://example.org/robots.txt'], $this->web->requested);
    }

    public function test_robots_is_checked_for_the_host_a_redirect_lands_on(): void
    {
        $this->web->host('example.org', '93.184.216.34')->host('www.example.org', '93.184.216.34')
            ->redirect('http://example.org/', 'http://www.example.org/')
            ->page('http://www.example.org/robots.txt', "User-agent: gochabot\nDisallow: /\n", 200, ['Content-Type' => 'text/plain'])
            ->page('http://www.example.org/', '<p>home</p>');

        $this->assertRefused(WebsiteReadException::ROBOTS_DISALLOWED, fn () => $this->read('http://example.org/'));
        $this->assertNotContains('http://www.example.org/', $this->web->requested);
    }

    // ---- the whole read ----

    public function test_it_reads_the_home_page_and_a_few_same_site_pages(): void
    {
        $home = <<<'HTML'
            <!doctype html><html><head>
              <title>Luigi's  Pizza</title>
              <meta name="description" content="Wood-fired pizza in Leeds.">
              <meta property="og:image" content="/img/cover.jpg">
              <meta property="og:site_name" content="Luigi's">
              <style>.x{color:red}</style>
              <script>var secret = "SCRIPT_TEXT";</script>
              <script type="application/ld+json">{"@context":"https://schema.org","@type":"Restaurant","name":"Luigi's","telephone":"+44 113 496 0000","address":{"@type":"PostalAddress","streetAddress":"1 High St"}}</script>
              <script type="application/ld+json">{ not json </script>
            </head><body>
              <nav style="display:none"><a href="/menu">Menu</a> <a href="/about-us">About</a>
                <a href="/contact">Contact</a> <a href="/opening-hours">Hours</a> <a href="/prices">Prices</a>
                <a href="/shop">Shop</a> <a href="/login">Login</a> <a href="/menu.pdf">Menu PDF</a>
                <a href="https://facebook.example.net/luigi">Facebook</a>
                <a href="http://127.0.0.1/admin">Admin</a>
                <a href="mailto:hello@luigi.example.org?subject=Hi">Email</a> <a href="tel:+44-113-496-0000">Call</a></nav>
              <h1>Welcome   to
                 Luigi's</h1>
              <p>Open&nbsp;daily. Call 0113 496 0001 today.</p>
              <noscript>NOSCRIPT_TEXT</noscript>
              <div hidden>HIDDEN_ATTR</div>
              <div aria-hidden="true">ARIA_HIDDEN</div>
              <span style="color:red; visibility: hidden">STYLE_HIDDEN</span>
              <p style="font-size:0">ZERO_SIZE</p>
              <template>TEMPLATE_TEXT</template>
              <!-- COMMENT_TEXT -->
              <p>Zero&#8203;width and &#x202E;override&#xE0041; gone.</p>
              <address>1 High St, Leeds LS1 1AA</address>
              <img src="/img/pizza.jpg" alt="A pizza">
              <img src="https://cdn.example.net/a/b.webp" alt="">
              <img src="data:image/gif;base64,R0lGOD" data-src="/img/lazy.jpg">
              <img src="/pixel.gif" width="1" height="1">
              <img src="http://10.0.0.1/internal.png">
              <img src="javascript:alert(1)">
            </body></html>
            HTML;

        $this->web->host('luigi.example.org', '93.184.216.34')
            ->page('https://luigi.example.org/robots.txt', "User-agent: *\nDisallow: /prices\n", 200, ['Content-Type' => 'text/plain'])
            ->page('https://luigi.example.org/', $home)
            ->page('https://luigi.example.org/menu', '<h1>Menu</h1><table><tr><td>Margherita</td><td>£9</td></tr></table>')
            ->page('https://luigi.example.org/opening-hours', '<p>Mon-Sun 12:00-22:00</p>')
            ->page('https://luigi.example.org/contact', '<p>Find us</p>')
            ->page('https://luigi.example.org/about-us', '<p>Since 1990</p>')
            ->page('https://luigi.example.org/shop', '<p>Shop</p>');

        $result = $this->read('https://luigi.example.org');

        $this->assertSame('https://luigi.example.org/', $result['finalUrl']);
        $this->assertSame(RobotsRules::POLICY_RULES, $result['robotsPolicy']);

        // Home plus four pages at most, best kinds first; /prices is disallowed by robots.txt.
        $this->assertSame(
            ['home', 'menu', 'hours', 'contact', 'about'],
            array_column($result['pages'], 'kind'),
        );
        $this->assertSame([['kind' => 'prices', 'reason' => 'robots_disallowed']], $result['skipped']);
        $this->assertNotContains('https://luigi.example.org/prices', $this->web->requested);
        $this->assertNotContains('https://luigi.example.org/login', $this->web->requested);
        $this->assertNotContains('https://luigi.example.org/menu.pdf', $this->web->requested);
        foreach ($this->web->requested as $url) {
            $this->assertStringStartsWith('https://luigi.example.org/', $url, 'The reader never leaves the site.');
        }

        $page = $result['pages'][0];
        $this->assertSame("Luigi's Pizza", $page['title']);
        $this->assertSame('Wood-fired pizza in Leeds.', $page['description']);
        $this->assertSame(
            "Welcome to Luigi's\nOpen daily. Call 0113 496 0001 today.\nZerowidth and override gone.\n1 High St, Leeds LS1 1AA",
            $page['text'],
        );
        foreach (['SCRIPT_TEXT', 'NOSCRIPT_TEXT', 'HIDDEN_ATTR', 'ARIA_HIDDEN', 'STYLE_HIDDEN', 'ZERO_SIZE', 'TEMPLATE_TEXT', 'COMMENT_TEXT', 'color:red'] as $hidden) {
            $this->assertStringNotContainsString($hidden, json_encode($result));
        }
        $this->assertSame('Menu Margherita £9', str_replace("\n", ' ', $result['pages'][1]['text']));

        // JSON-LD is parsed data; the broken block is dropped.
        $this->assertCount(1, $page['jsonLd']);
        $this->assertSame('Restaurant', $page['jsonLd'][0]['@type']);
        $this->assertSame('1 High St', $page['jsonLd'][0]['address']['streetAddress']);

        // Image candidates: absolute URLs only, nothing downloaded, nothing internal.
        $this->assertSame([
            ['url' => 'https://luigi.example.org/img/cover.jpg', 'alt' => '', 'source' => 'og', 'sameSite' => true],
            ['url' => 'https://luigi.example.org/img/pizza.jpg', 'alt' => 'A pizza', 'source' => 'img', 'sameSite' => true],
            ['url' => 'https://cdn.example.net/a/b.webp', 'alt' => '', 'source' => 'img', 'sameSite' => false],
            ['url' => 'https://luigi.example.org/img/lazy.jpg', 'alt' => '', 'source' => 'img', 'sameSite' => true],
        ], $result['images']);
        foreach ($this->web->requested as $url) {
            $this->assertStringNotContainsString('/img/', $url);
        }

        $this->assertSame(['hello@luigi.example.org'], $result['hints']['emails']);
        $this->assertSame(['+441134960000', '01134960001'], $result['hints']['phones']);
        $this->assertSame(['1 High St, Leeds LS1 1AA'], $result['hints']['addresses']);
    }

    public function test_a_sub_page_that_redirects_off_site_or_inside_is_skipped(): void
    {
        $this->web->host('example.org', '93.184.216.34')->host('other.example.net', '93.184.216.40')
            ->page('http://example.org/', '<a href="/menu">Menu</a><a href="/contact">Contact</a><p>Home</p>')
            ->redirect('http://example.org/menu', 'http://other.example.net/menu')
            ->redirect('http://example.org/contact', 'http://169.254.169.254/latest/meta-data/')
            ->page('http://other.example.net/menu', 'elsewhere');

        $result = $this->read('http://example.org/');

        $this->assertSame(['home'], array_column($result['pages'], 'kind'));
        $this->assertSame([
            ['kind' => 'menu', 'reason' => 'off_site'],
            ['kind' => 'contact', 'reason' => 'address_blocked'],
        ], $result['skipped']);
        $this->assertNotContains('http://other.example.net/menu', $this->web->requested);
    }

    public function test_page_text_is_capped(): void
    {
        config(['gocha.website_reader.max_text_chars' => 100]);
        $this->web->host('example.org', '93.184.216.34')
            ->page('http://example.org/', '<p>'.str_repeat('word ', 5000).'</p>');

        $result = $this->read('http://example.org/');

        $this->assertSame(100, mb_strlen($result['pages'][0]['text']));
        $this->assertTrue($result['pages'][0]['truncated']);
    }

    public function test_a_home_page_that_fails_fails_the_read(): void
    {
        $this->web->host('example.org', '93.184.216.34');
        $this->assertRefused(WebsiteReadException::HTTP_ERROR, fn () => $this->read('http://example.org/'));

        $this->web->page('http://example.org/', '%PDF', 200, ['Content-Type' => 'application/pdf']);
        $this->assertRefused(WebsiteReadException::NOT_HTML, fn () => $this->read('http://example.org/'));
    }
}
