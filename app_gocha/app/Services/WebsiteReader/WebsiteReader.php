<?php

namespace App\Services\WebsiteReader;

/**
 * Reads one business website (3-04): the home page plus a few same-site
 * pages picked by a keyword heuristic (menu, prices, hours, contact, about),
 * inside a fixed budget of requests, bytes and seconds, obeying robots.txt.
 *
 * Returns plain data for the AI extraction step (3-05). All of it is
 * untrusted: see docs/design/website-reader.md.
 */
class WebsiteReader
{
    public const RESULT_VERSION = 1;

    /** Kind => [priority, keywords]. Keywords are matched on URL path words and on link text words. */
    private const PAGE_KINDS = [
        'menu' => [100, ['menu', 'menus', 'food', 'drinks', 'carta', 'speisekarte', 'karte', 'منيو', 'قائمة']],
        'prices' => [90, ['prices', 'pricing', 'price', 'pricelist', 'rates', 'services', 'treatments', 'tarifs', 'preise', 'precios', 'servicios', 'leistungen', 'خدمات', 'الأسعار']],
        'hours' => [85, ['hours', 'opening', 'horario', 'horarios', 'horaires', 'oeffnungszeiten', 'öffnungszeiten']],
        'contact' => [80, ['contact', 'contacts', 'kontakt', 'contacto', 'location', 'locations', 'directions', 'اتصل', 'تواصل']],
        'about' => [70, ['about', 'story', 'nosotros', 'propos', 'ueber', 'über', 'عن', 'نحن']],
        'products' => [60, ['products', 'shop', 'catalog', 'catalogue', 'store', 'collection', 'collections']],
    ];

    /** Pages that never help and often sit behind a login. */
    private const SKIP_WORDS = [
        'login', 'signin', 'signup', 'register', 'account', 'cart', 'checkout', 'basket', 'privacy', 'terms',
        'cookie', 'cookies', 'legal', 'admin', 'wp-admin', 'logout', 'feed', 'search',
    ];

    private const PAGE_EXTENSIONS = ['', 'html', 'htm', 'php', 'asp', 'aspx', 'jsp'];

    public function __construct(private readonly SafeFetcher $fetcher, private readonly HtmlExtractor $extractor) {}

    /**
     * @return array<string, mixed> the stored result (see docs/design/website-reader.md)
     *
     * @throws WebsiteReadException when the home page cannot be read
     */
    public function read(string $url): array
    {
        $config = (array) config('gocha.website_reader');
        $maxPages = max(1, (int) $config['max_pages']);
        $maxBytes = (int) $config['max_bytes'];
        $maxText = (int) $config['max_text_chars'];
        $maxImages = (int) $config['max_images'];
        $delayMs = (int) $config['page_delay_ms'];

        $start = SafeUrl::parse($url);
        $budget = new FetchBudget((int) $config['max_requests'], (float) $config['deadline']);
        /** @var array<string, RobotsRules> $robots */
        $robots = [];

        $robotsCheck = function (SafeUrl $hop) use (&$robots, $budget): void {
            // Address check first, so a blocked or unknown host is reported as
            // that and not as "robots.txt unreachable". The budget remembers the
            // answer: the robots.txt request and fetch() reuse it and pin it.
            $this->fetcher->checkedAddress($hop, $budget);
            $rules = $robots[$hop->origin()] ??= $this->robotsFor($hop, $budget);
            if (! $rules->isAllowed($hop->pathAndQuery)) {
                throw new WebsiteReadException(
                    $rules->policy === RobotsRules::POLICY_UNREACHABLE_DISALLOW_ALL
                        ? WebsiteReadException::ROBOTS_UNREACHABLE
                        : WebsiteReadException::ROBOTS_DISALLOWED
                );
            }
        };

        // Home page. It may redirect to another host (example.com -> www.example.com,
        // or a new domain): each hop is checked for SSRF and for robots.txt.
        $home = $this->fetcher->fetch($start, $budget, $maxBytes, true, $robotsCheck);
        if (! $home->isSuccess()) {
            throw new WebsiteReadException(WebsiteReadException::HTTP_ERROR);
        }
        $site = $home->url->siteKey();
        $homeData = $this->extractor->extract($home->body, $home->url, $home->contentType, $maxText, $maxImages);

        $pages = [$this->page('home', $home, $homeData)];
        $skipped = [];
        $collected = [$homeData];

        $subPageCheck = function (SafeUrl $hop) use ($robotsCheck, $site): void {
            // Sub-pages must stay on the site, redirects included.
            if ($hop->siteKey() !== $site) {
                throw new WebsiteReadException(WebsiteReadException::OFF_SITE);
            }
            $robotsCheck($hop);
        };

        // Candidates in order of usefulness. A skipped one (robots.txt, error) makes
        // room for the next; the request budget bounds the total work either way.
        foreach ($this->pickLinks($homeData['links'], $home->url) as [$kind, $link]) {
            if (count($pages) >= $maxPages) {
                break;
            }
            if ($delayMs > 0) {
                usleep($delayMs * 1000);   // be a polite visitor
            }
            try {
                $response = $this->fetcher->fetch(SafeUrl::parse($link), $budget, $maxBytes, true, $subPageCheck);
                if (! $response->isSuccess()) {
                    throw new WebsiteReadException(WebsiteReadException::HTTP_ERROR);
                }
            } catch (WebsiteReadException $e) {
                $skipped[] = ['kind' => $kind, 'reason' => $e->reason];
                if ($e->reason === WebsiteReadException::BUDGET_EXCEEDED) {
                    break;
                }

                continue;
            }
            $data = $this->extractor->extract($response->body, $response->url, $response->contentType, $maxText, $maxImages);
            $pages[] = $this->page($kind, $response, $data);
            $collected[] = $data;
        }

        $images = [];
        $hints = ['emails' => [], 'phones' => [], 'addresses' => []];
        foreach ($collected as $data) {
            foreach ($data['images'] as $image) {
                if (count($images) < $maxImages) {
                    $images[$image['url']] ??= $image;
                }
            }
            foreach (array_keys($hints) as $key) {
                foreach ($data[$key] as $value) {
                    $hints[$key][$value] = true;
                }
            }
        }

        return [
            'version' => self::RESULT_VERSION,
            'requestedUrl' => (string) $start,
            'finalUrl' => (string) $home->url,
            'site' => $site,
            'robotsPolicy' => ($robots[$home->url->origin()] ?? RobotsRules::allowAll())->policy,
            'siteName' => $homeData['siteName'],
            'pages' => $pages,
            'images' => array_values($images),
            'hints' => [
                'emails' => array_slice(array_keys($hints['emails']), 0, 10),
                'phones' => array_slice(array_map('strval', array_keys($hints['phones'])), 0, 10),
                'addresses' => array_slice(array_keys($hints['addresses']), 0, 5),
            ],
            'skipped' => $skipped,
            'requests' => $budget->requests(),
            // Set when the stored result was cut to fit its size cap (BusinessWebsiteReadService::encodeResult).
            'truncated' => false,
        ];
    }

    /**
     * robots.txt for the origin of $url. When it cannot be fetched we follow
     * RFC 9309: 4xx means "no robots.txt, everything allowed"; a server
     * error, 429, timeout, network error or blocked redirect means
     * "unreachable, nothing allowed".
     */
    private function robotsFor(SafeUrl $url, FetchBudget $budget): RobotsRules
    {
        try {
            $response = $this->fetcher->fetch(
                $url->resolve('/robots.txt'),
                $budget,
                (int) config('gocha.website_reader.robots_max_bytes'),
                false,
            );
        } catch (WebsiteReadException $e) {
            if ($e->reason === WebsiteReadException::BUDGET_EXCEEDED) {
                throw $e;
            }

            return RobotsRules::disallowAll();
        }

        if ($response->isSuccess()) {
            return RobotsRules::parse($response->body, (string) config('gocha.website_reader.robots_token'));
        }
        if ($response->status >= 400 && $response->status < 500 && $response->status !== 429) {
            return RobotsRules::allowAll();
        }

        return RobotsRules::disallowAll();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function page(string $kind, FetchedResponse $response, array $data): array
    {
        return [
            'kind' => $kind,
            'url' => (string) $response->url,
            'title' => $data['title'],
            'description' => $data['description'],
            'text' => $data['text'],
            'truncated' => $response->truncated || $data['textTruncated'],
            'jsonLd' => $data['jsonLd'],
        ];
    }

    /**
     * At most one link per kind, best kinds first.
     *
     * @param  list<array{url: string, text: string}>  $links
     * @return list<array{0: string, 1: string}> [kind, url]
     */
    private function pickLinks(array $links, SafeUrl $home): array
    {
        $best = [];
        foreach ($links as $link) {
            try {
                $url = SafeUrl::parse($link['url']);
            } catch (WebsiteReadException) {
                continue;
            }
            $path = rawurldecode($url->path());
            if (rtrim($path, '/') === rtrim($home->path(), '/')) {
                continue;
            }
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (! in_array($extension, self::PAGE_EXTENSIONS, true)) {
                continue;
            }

            $pathWords = $this->words($path);
            $textWords = $this->words($link['text']);
            if (array_intersect($pathWords, self::SKIP_WORDS) !== []) {
                continue;
            }

            foreach (self::PAGE_KINDS as $kind => [$priority, $keywords]) {
                $inPath = array_intersect($pathWords, $keywords) !== [];
                if (! $inPath && array_intersect($textWords, $keywords) === []) {
                    continue;
                }
                // A keyword in the path beats one in the text; then the shorter path.
                $score = [$inPath ? 1 : 0, -strlen($path)];
                if (! isset($best[$kind]) || $score > $best[$kind]['score']) {
                    $best[$kind] = ['score' => $score, 'url' => (string) $url, 'priority' => $priority];
                }

                break;
            }
        }

        uasort($best, static fn (array $a, array $b): int => $b['priority'] <=> $a['priority']);

        $picked = [];
        $used = [];
        foreach ($best as $kind => $entry) {
            if (isset($used[$entry['url']])) {
                continue;
            }
            $used[$entry['url']] = true;
            $picked[] = [$kind, $entry['url']];
        }

        return $picked;
    }

    /**
     * @return list<string>
     */
    private function words(string $text): array
    {
        return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(mb_scrub($text, 'UTF-8'))) ?: []));
    }
}
