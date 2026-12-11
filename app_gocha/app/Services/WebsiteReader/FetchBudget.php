<?php

namespace App\Services\WebsiteReader;

/**
 * What one website read may spend: a number of HTTP requests (pages,
 * robots.txt files and every redirect hop count) and a wall-clock deadline.
 *
 * It also remembers the address each host was resolved to and checked at,
 * so a host is looked up once per read: the robots check, the robots.txt
 * request and the page request of the same host all use that one answer.
 */
final class FetchBudget
{
    private int $requests = 0;

    private float $deadline;

    /** @var array<string, string> lower-case host => checked address */
    private array $addresses = [];

    public function __construct(private readonly int $maxRequests, float $seconds)
    {
        $this->deadline = microtime(true) + $seconds;
    }

    /**
     * Call before every request. Returns the timeout that request may use.
     *
     * @throws WebsiteReadException
     */
    public function take(float $perRequestTimeout): float
    {
        $left = $this->secondsLeft();
        if ($this->requests >= $this->maxRequests || $left < 1.0) {
            throw new WebsiteReadException(WebsiteReadException::BUDGET_EXCEEDED);
        }
        $this->requests++;

        return min($perRequestTimeout, $left);
    }

    /**
     * Call before every DNS lookup. A lookup is not under our timeout (the
     * system resolver uses its own), so none may start once the read is out of time.
     *
     * @throws WebsiteReadException
     */
    public function ensureTimeLeft(): void
    {
        if ($this->secondsLeft() < 1.0) {
            throw new WebsiteReadException(WebsiteReadException::BUDGET_EXCEEDED);
        }
    }

    public function addressFor(string $host): ?string
    {
        return $this->addresses[strtolower($host)] ?? null;
    }

    public function rememberAddress(string $host, string $address): void
    {
        $this->addresses[strtolower($host)] = $address;
    }

    public function requests(): int
    {
        return $this->requests;
    }

    private function secondsLeft(): float
    {
        return $this->deadline - microtime(true);
    }
}
