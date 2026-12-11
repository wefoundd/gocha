<?php

namespace Tests\Support;

use App\Services\WebsiteReader\HostResolver;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A fake internet for the website reader tests: a DNS table and a Guzzle
 * handler in one. No test that uses it touches the network. Like cURL, the
 * handler calls on_headers first, then feeds the body to the sink in chunks
 * and fails the transfer when the sink refuses a chunk.
 */
class FakeWebsite implements HostResolver
{
    /** @var array<string, list<list<string>>> host => queue of DNS answers (the last one repeats) */
    private array $dns = [];

    /** @var array<string, Response> */
    private array $pages = [];

    /** @var list<string> */
    public array $requested = [];

    /** @var list<array<string, mixed>> */
    public array $options = [];

    /** @var list<string> */
    public array $lookups = [];

    public int $bytesServed = 0;

    /** @var (callable(string): void)|null Called with the URL of every request before it is answered. */
    public $onRequest = null;

    /**
     * @param  string|list<string>  ...$answers  one or more successive DNS answers
     */
    public function host(string $host, string|array ...$answers): self
    {
        $this->dns[$host] = array_map(static fn ($a) => (array) $a, $answers);

        return $this;
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function page(string $url, string $body = '', int $status = 200, array $headers = []): self
    {
        $this->pages[$url] = new Response($status, $headers + ['Content-Type' => 'text/html; charset=utf-8'], $body);

        return $this;
    }

    public function redirect(string $url, string $location, int $status = 302): self
    {
        $this->pages[$url] = new Response($status, ['Location' => $location]);

        return $this;
    }

    public function resolve(string $host): array
    {
        $this->lookups[] = $host;
        $queue = $this->dns[$host] ?? [];
        if ($queue === []) {
            return [];
        }
        if (count($queue) > 1) {
            return array_shift($this->dns[$host]);
        }

        return $queue[0];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $url = (string) $request->getUri();
        $this->requested[] = $url;
        if ($this->onRequest !== null) {
            ($this->onRequest)($url);
        }
        $this->options[] = $options + ['_user_agent' => $request->getHeaderLine('User-Agent')];

        $response = $this->pages[$url] ?? new Response(404, ['Content-Type' => 'text/html'], 'not found');

        if (isset($options['on_headers'])) {
            try {
                $options['on_headers']($response);
            } catch (\Throwable $e) {
                return Create::rejectionFor(new RequestException('An error was encountered during the on_headers event', $request, $response, $e));
            }
        }

        $sink = $options['sink'] ?? null;
        if (! $sink instanceof StreamInterface) {
            throw new RuntimeException('The website reader must always pass a sink.');
        }
        $body = (string) $response->getBody();
        foreach (str_split($body, 8192) as $chunk) {
            if ($chunk === '') {
                break;
            }
            $this->bytesServed += strlen($chunk);
            if ($sink->write($chunk) !== strlen($chunk)) {
                return Create::rejectionFor(new RequestException('cURL error 23: Failure writing output to destination', $request, null, null, ['errno' => 23]));
            }
        }

        return Create::promiseFor($response);
    }

    /** The address the request for $url was pinned to, from CURLOPT_RESOLVE. */
    public function pinFor(string $url): ?string
    {
        $index = array_search($url, $this->requested, true);
        if ($index === false) {
            return null;
        }

        return $this->options[$index]['curl'][CURLOPT_RESOLVE][0] ?? null;
    }
}
