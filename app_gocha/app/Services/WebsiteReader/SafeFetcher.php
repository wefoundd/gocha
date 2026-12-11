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
 */
class SafeFetcher
{
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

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
        $maxRedirects = (int) config('gocha.website_reader.max_redirects', 3);
        $current = $url;

        for ($redirects = 0; ; $redirects++) {
            if ($hopCheck !== null) {
                $hopCheck($current);
            }

            $address = $this->checkedAddress($current, $budget);
            $timeout = $budget->take((float) config('gocha.website_reader.request_timeout', 10));
            $response = $this->request($current, $address, $timeout, $maxBytes, $htmlOnly);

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
    private function request(SafeUrl $url, string $address, float $timeout, int $maxBytes, bool $htmlOnly): FetchedResponse
    {
        $sink = new CappedSink($maxBytes);
        $head = null;
        $connectedTo = null;

        $options = [
            'headers' => [
                'User-Agent' => (string) config('gocha.website_reader.user_agent'),
                'Accept' => $htmlOnly ? 'text/html,application/xhtml+xml;q=0.9' : 'text/plain,*/*;q=0.1',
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
            'on_headers' => static function (ResponseInterface $response) use (&$head, $htmlOnly): void {
                $head = $response;
                $status = $response->getStatusCode();
                if ($htmlOnly && $status >= 200 && $status < 300 && ! self::isHtml($response->getHeaderLine('Content-Type'))) {
                    // Thrown before the body: nothing that is not HTML is downloaded.
                    throw new WebsiteReadException(WebsiteReadException::NOT_HTML);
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

    private function transportReason(Throwable $e): string
    {
        $errno = method_exists($e, 'getHandlerContext') ? ($e->getHandlerContext()['errno'] ?? null) : null;
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            return WebsiteReadException::TIMEOUT;
        }

        return $e instanceof ConnectException ? WebsiteReadException::CONNECT_FAILED : WebsiteReadException::HTTP_ERROR;
    }
}
