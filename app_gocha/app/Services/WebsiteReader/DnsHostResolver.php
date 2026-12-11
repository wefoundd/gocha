<?php

namespace App\Services\WebsiteReader;

class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        // The trailing dot makes the name absolute, so the server's DNS search
        // list can never turn "example.com" into "example.com.internal".
        $name = rtrim($host, '.').'.';
        $addresses = [];

        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $key) {
            $records = @dns_get_record($name, $type);
            if (! is_array($records)) {
                continue;
            }
            foreach ($records as $record) {
                if (isset($record[$key]) && is_string($record[$key])) {
                    $addresses[] = $record[$key];
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
