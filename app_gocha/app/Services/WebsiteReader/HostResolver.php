<?php

namespace App\Services\WebsiteReader;

/**
 * DNS lookup behind an interface so tests never touch the network.
 */
interface HostResolver
{
    /**
     * Every A and AAAA address of the host, as text. Empty when it does not resolve.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
