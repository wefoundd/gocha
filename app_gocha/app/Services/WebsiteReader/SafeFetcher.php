<?php

namespace App\Services\WebsiteReader;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The only code path that makes an outbound request for the website reader
 * (3-04, docs/design/website-reader.md). For every request, redirects
 * included:
 *
 *  1. the URL passes SafeUrl (scheme, no userinfo, port, host spelling);
 *  2. the host is resolved here, once per read (FetchBudget remembers the
 *     answer), and only while the read has time left; every address must be
 *     public (IpGuard);
 *  3. cURL is pinned to the address that was checked (CURLOPT_RESOLVE), so a
 *     second DNS answer cannot move the connection to an internal address;
 *  4. redirects are not followed by cURL: the Location is parsed and goes
 *     back to step 1, at most `max_redirects` times;
 *  5. the body is cut off at the size cap while it streams (CappedSink).
 *
 * Proxies from the environment are ignored, cookies and credentials are
 * never sent, and TLS certificates are verified.
 *
 * Content types: `fetch()` takes HTML only (pages) or anything (robots.txt).
 * `fetchImage()` (3-07, business photos from the owner's website) takes only
 * JPEG, PNG, WebP or GIF, with the caller's own size cap; every rule above is
 * the same.
 */
class SafeFetcher
{
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    private const MODE_ANY = 'any';

    private const MODE_HTML = 'html';

    private const MODE_IMAGE = 'image';

    /** Raster types a business photo may come as (3-07). No SVG: it is a document, not a picture. */
    private const IMAGE_TYPES = ['image/jpeg', 'image/pjpeg', 'image/png', 'image/webp', 'image/gif'];

    /** @var callable|null */
    private $handler;

    /**
     * @param  callable|null  $handler  Guzzle handler; tests pass a fake. Null = a new cURL handler per request.
     */
    public function __construct(private readonly HostResolver $resolver, ?callable $handler = null)
    {
        $this->handler = $handler;
    }

    /**
     * @param  callable(SafeUrl): void|null  $hopCheck  Called for the first URL and for every redirect target, before it is requested.
     *
     * @throws WebsiteReadException
     */
    public function fetch(SafeUrl $url, FetchBudget $budget, int $maxBytes, bool $htmlOnly, ?callable $hopCheck = null): FetchedResponse
    {
        return $this->fetchAs($url, $budget, $maxBytes, $htmlOnly ? self::MODE_HTML : self::MODE_ANY, $hopCheck);
    }

    /**
     * One image for the business photo import (3-07). Same SSRF rules, pin
     * and redirect checks as fetch(); a 2xx answer that is not JPEG, PNG,
     * WebP or GIF is refused on its headers (`not_image`) before any body
     * byte is read, and the body is cut off at $maxBytes while it streams
     * (`truncated`). The caller still checks the bytes themselves.
     *
     * @param  callable(SafeUrl): void|null  $hopCheck  Called for the first URL and for every redirect target.
     *
     * @throws WebsiteReadException
     */
    public function fetchImage(SafeUrl $url, FetchBudget $budget, int $maxBytes, ?callable $hopCheck = null): FetchedResponse
    {
        return $this->fetchAs($url, $budget, $maxBytes, self::MODE_IMAGE, $hopCheck);
    }

    /**
     * @throws WebsiteReadException
     */
    private function fetchAs(SafeUrl $url, FetchBudget $budget, int $maxBytes, string $mode, ?callable $hopCheck): FetchedResponse
    {
        $maxRedirects = (int) config('gocha.website_reader.max_redirects', 3);
        $current = $url;

        for ($redirects = 0; ; $redirects++) {
            if ($hopCheck !== null) {
                $hopCheck($current);
            }

            $address = $this->checkedAddress($current, $budget);
            $timeout = $budget->take((float) config('gocha.website_reader.request_timeout', 10));
            $response = $this->request($current, $address, $timeout, $maxBytes, $mode);

            if (! in_array($response->status, self::REDIRECT_STATUSES, true)) {
                return $response;
            }

            if ($redirects >= $maxRedirects) {
                throw new WebsiteReadException(WebsiteReadException::TOO_MANY_REDIRECTS);
            }

            $location = $response->location;
            if ($location === '') {
                throw new WebsiteReadException(WebsiteReadException::BAD_REDIRECT);
            }
            try {
                // parse() runs again inside resolve(): scheme, userinfo, port and
                // IP-literal rules apply to the target. Its DNS check is the next loop turn.
                $current = $current->resolve($location);
            } catch (WebsiteReadException $e) {
                throw new WebsiteReadException(
                    $e->reason === WebsiteReadException::INVALID_URL ? WebsiteReadException::BAD_REDIRECT : $e->reason
                );
            }
        }
    }

    /**
     * Resolves the host and returns the one address to connect to. Refuses
     * the host when ANY of its addresses is not public: a name that mixes
     * public and internal answers is not a normal website.
     *
     * A host already checked in this read is not looked up again: the
     * address from the first lookup is reused (and pinned) for every later
     * request to it. No lookup starts once the read's deadline is near,
     * because the system resolver's own timeout is not ours.
     *
     * @throws WebsiteReadException
     */
    public function checkedAddress(SafeUrl $url, FetchBudget $budget): string
    {
        if ($url->ipLiteral !== null) {
            $addresses = [$url->ipLiteral];
        } else {
            $known = $budget->addressFor($url->host);
            if ($known !== null) {
                return $known;
            }
            $budget->ensureTimeLeft();
            $addresses = $this->resolver->resolve($url->host);
        }
        if ($addresses === []) {
            throw new WebsiteReadException(WebsiteReadException::DNS_FAILED);
        }

        $chosen = null;
        foreach ($addresses as $address) {
            if (! is_string($address) || ! IpGuard::isPublic($address)) {
                throw new WebsiteReadException(WebsiteReadException::ADDRESS_BLOCKED);
            }
            // Prefer IPv4: many servers have no IPv6 route.
            if ($chosen === null || (! IpGuard::isIpv4($chosen) && IpGuard::isIpv4($address))) {
                $chosen = $address;
            }
        }

        if ($url->ipLiteral === null) {
            $budget->rememberAddress($url->host, $chosen);
        }

        return $chosen;
    }

    /**
     * @throws WebsiteReadException
     */
    private function request(SafeUrl $url, string $address, float $timeout, int $maxBytes, string $mode): FetchedResponse
    {
        $sink = new CappedSink($maxBytes);
        $head = null;
        $connectedTo = null;

        $options = [
            'headers' => [
                'User-Agent' => (string) config('gocha.website_reader.user_agent'),
                'Accept' => match ($mode) {
                    self::MODE_HTML => 'text/html,application/xhtml+xml;q=0.9',
                    self::MODE_IMAGE => 'image/jpeg,image/png,image/webp,image/gif;q=0.9',
                    default => 'text/plain,*/*;q=0.1',
                },
            ],
            'allow_redirects' => false,
            'http_errors' => false,
            'cookies' => false,
            // An empty string turns proxies off, including HTTP_PROXY from the
            // environment. Through a proxy the pin below would mean nothing.
            'proxy' => '',
            'protocols' => ['http', 'https'],
            'verify' => true,
            'decode_content' => true,
            'connect_timeout' => min((float) config('gocha.website_reader.connect_timeout', 5), $timeout),
            'timeout' => $timeout,
            'sink' => $sink,
            'on_headers' => static function (ResponseInterface $response) use (&$head, $mode): void {
                $head = $response;
                $status = $response->getStatusCode();
                if ($status < 200 || $status >= 300) {
                    return;
                }
                // Thrown before the body: nothing of the wrong type is downloaded.
                if ($mode === self::MODE_HTML && ! self::isHtml($response->getHeaderLine('Content-Type'))) {
                    throw new WebsiteReadException(WebsiteReadException::NOT_HTML);
                }
                if ($mode === self::MODE_IMAGE && ! self::isImage($response->getHeaderLine('Content-Type'))) {
                    throw new WebsiteReadException(WebsiteReadException::NOT_IMAGE);
                }
            },
            'on_stats' => static function (TransferStats $stats) use (&$connectedTo): void {
                $connectedTo = $stats->getHandlerStat('primary_ip');
            },
            'curl' => [
                // Fresh connection every time: never reuse one opened for another address.
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
            ],
        ];

        if ($url->ipLiteral === null) {
            // The pin: cURL connects to the address we checked and does no lookup of its own.
            $pinned = IpGuard::isIpv4($address) ? $address : '['.$address.']';
            $options['curl'][CURLOPT_RESOLVE] = [$url->host.':'.$url->port.':'.$pinned];
        }

        // A new handler per request, so no DNS cache or connection outlives it.
        $client = new Client(['handler' => $this->handler ?? new CurlHandler]);

        $overflowed = false;
        try {
            $response = $client->request('GET', (string) $url, $options);
        } catch (Throwable $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof WebsiteReadException) {
                    throw new WebsiteReadException($cause->reason);
                }
            }
            if (! ($sink->overflowed() && $head instanceof ResponseInterface)) {
                // Reason code only: transport messages can quote the URL.
                throw new WebsiteReadException($this->transportReason($e));
            }
            // cURL stopped because the sink refused more bytes: keep what fits.
            $response = $head;
            $overflowed = true;
        }

        // Belt and braces for the pin: the address cURL says it used must be
        // the one we checked. Without this a silent pinning failure would go unseen.
        if (is_string($connectedTo) && $connectedTo !== ''
            && (! IpGuard::isPublic($connectedTo) || ! IpGuard::same($connectedTo, $address))) {
            throw new WebsiteReadException(WebsiteReadException::ADDRESS_BLOCKED);
        }

        $status = $response->getStatusCode();
        if (in_array($status, self::REDIRECT_STATUSES, true)) {
            // A redirect body is never used.
            return new FetchedResponse($url, $status, '', '', false, trim($response->getHeaderLine('Location')));
        }

        return new FetchedResponse(
            $url,
            $status,
            $response->getHeaderLine('Content-Type'),
            $sink->kept(),
            $overflowed || $sink->overflowed(),
        );
    }

    public static function isHtml(string $contentType): bool
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        return $type === 'text/html' || $type === 'application/xhtml+xml';
    }

    public static function isImage(string $contentType): bool
    {
        return in_array(strtolower(trim(explode(';', $contentType)[0])), self::IMAGE_TYPES, true);
    }

    private function transportReason(Throwable $e): string
    {
        $errno = method_exists($e, 'getHandlerContext') ? ($e->getHandlerContext()['errno'] ?? null) : null;
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            return WebsiteReadException::TIMEOUT;
        }

        return $e instanceof ConnectException ? WebsiteReadException::CONNECT_FAILED : WebsiteReadException::HTTP_ERROR;
    }
}
