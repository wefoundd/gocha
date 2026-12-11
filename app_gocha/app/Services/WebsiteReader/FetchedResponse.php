<?php

namespace App\Services\WebsiteReader;

/**
 * The end of one safe fetch: the URL that finally answered (after checked
 * redirects) and at most the capped number of body bytes. Untrusted data.
 */
final class FetchedResponse
{
    public function __construct(
        public readonly SafeUrl $url,
        public readonly int $status,
        public readonly string $contentType,
        public readonly string $body,
        public readonly bool $truncated,
        /** Location header of a redirect answer; the caller re-checks it. */
        public readonly string $location = '',
    ) {}

    public function isSuccess(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
