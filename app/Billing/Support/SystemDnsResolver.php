<?php

namespace App\Billing\Support;

class SystemDnsResolver implements DnsResolver
{
    public function resolve(string $host): array
    {
        $ips = [];

        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }

        if ($ips === []) {
            $ips = @gethostbynamel($host) ?: [];
        }

        $valid = array_filter($ips, fn ($ip) => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false);

        return array_values(array_unique($valid));
    }
}
