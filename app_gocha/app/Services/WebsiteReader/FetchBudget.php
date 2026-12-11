<?php

namespace App\Services\WebsiteReader;

/**
 * What one website read may spend: a number of HTTP requests (pages,
 * robots.txt files and every redirect hop count) and a wall-clock deadline.
 */
final class FetchBudget
{
    private int $requests = 0;

    private float $deadline;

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
        $left = $this->deadline - microtime(true);
        if ($this->requests >= $this->maxRequests || $left < 1.0) {
            throw new WebsiteReadException(WebsiteReadException::BUDGET_EXCEEDED);
        }
        $this->requests++;

        return min($perRequestTimeout, $left);
    }

    public function requests(): int
    {
        return $this->requests;
    }
}
