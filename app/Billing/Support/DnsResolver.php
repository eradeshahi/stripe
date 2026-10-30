<?php

namespace App\Billing\Support;

interface DnsResolver
{
    /** @return list<string> every A and AAAA answer for the host (empty when it does not resolve) */
    public function resolve(string $host): array;
}
