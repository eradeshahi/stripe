<?php

namespace App\Billing\Support;

/**
 * Decides where webhooks may be sent. validate() runs when an endpoint is saved (fail fast);
 * resolve() runs before every delivery and is the real SSRF defense: every DNS answer must be public.
 */
class WebhookUrlGuard
{
    private const DENIED_SUFFIXES = ['localhost', 'local', 'internal', 'lan', 'localdomain', 'intranet', 'home.arpa'];

    private const V4_BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    private const V6_BLOCKED = [
        '::/96', '100::/64', '2001::/23', '2001:db8::/32', '3fff::/20', '5f00::/16', '64:ff9b:1::/48',
        'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /** @var array<string, list<array{string, int}>> */
    private static array $packed = [];

    public function __construct(private readonly DnsResolver $dns) {}

    /**
     * @return array{url: string, host: string, port: int, scheme: string}
     *
     * @throws UnsafeWebhookDestination
     */
    public function parse(string $url, bool $livemode): array
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw $this->unsafe('The URL is empty, too long or contains invalid characters.');
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw $this->unsafe('The URL is not valid.');
        }

        if (isset($parts['user']) || isset($parts['pass']) || str_contains($url, '#')) {
            throw $this->unsafe('The URL must not contain credentials or a fragment.');
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true) || ($scheme === 'http' && $livemode)) {
            throw $this->unsafe($livemode ? 'Live mode webhook URLs must use https.' : 'Webhook URLs must use http or https.');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        if (! ($port === 443 || $port === 8443 || ($port === 80 && $scheme === 'http') || ($port >= 1024 && $port <= 65535))) {
            throw $this->unsafe("Port {$port} is not allowed for webhooks.");
        }

        $host = $this->normalizeHost($parts['host']);

        if (! $this->relaxed($livemode)) {
            $this->assertPublicHostname($host);
        }

        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        $authority = $host.(isset($parts['port']) ? ':'.$port : '');

        return ['url' => "{$scheme}://{$authority}{$path}{$query}", 'host' => $host, 'port' => $port, 'scheme' => $scheme];
    }

    /**
     * Storage-time check: syntax plus a best-effort DNS look. Hosts that do not resolve yet are accepted.
     *
     * @throws UnsafeWebhookDestination
     */
    public function validate(string $url, bool $livemode): string
    {
        $parsed = $this->parse($url, $livemode);

        if (! $this->relaxed($livemode)) {
            foreach ($this->dns->resolve($parsed['host']) as $ip) {
                $this->assertPublicIp($ip, $parsed['host']);
            }
        }

        return $parsed['url'];
    }

    /**
     * Resolves once and returns the single validated IP the request must be pinned to.
     *
     * @return array{ip: string, host: string, port: int, scheme: string, url: string}
     *
     * @throws UnsafeWebhookDestination
     */
    public function resolve(string $url, bool $livemode): array
    {
        $parsed = $this->parse($url, $livemode);
        $ips = $this->dns->resolve($parsed['host']);

        if ($ips === []) {
            throw new UnsafeWebhookDestination("Could not resolve {$parsed['host']}.", 'connect');
        }

        if (! $this->relaxed($livemode)) {
            foreach ($ips as $ip) {
                $this->assertPublicIp($ip, $parsed['host']);
            }
        }

        usort($ips, fn (string $a, string $b) => str_contains($a, ':') <=> str_contains($b, ':'));

        return ['ip' => $ips[0]] + $parsed;
    }

    public static function isBlockedIp(string $ip): bool
    {
        $bin = @inet_pton($ip);

        if ($bin === false) {
            return true;
        }

        if (strlen($bin) === 4) {
            return self::inAny($bin, self::V4_BLOCKED, 'v4') || $bin === "\xff\xff\xff\xff";
        }

        // IPv4-mapped, NAT64 and 6to4 addresses are judged by the IPv4 address they carry.
        if (str_starts_with($bin, str_repeat("\0", 10)."\xff\xff") || str_starts_with($bin, "\x00\x64\xff\x9b".str_repeat("\0", 8))) {
            return self::isBlockedIp(inet_ntop(substr($bin, 12)));
        }

        if (str_starts_with($bin, "\x20\x02")) {
            return self::isBlockedIp(inet_ntop(substr($bin, 2, 4)));
        }

        return self::inAny($bin, self::V6_BLOCKED, 'v6');
    }

    private function relaxed(bool $livemode): bool
    {
        return ! $livemode && (bool) config('billing.webhooks.allow_private_in_test') && app()->environment('local', 'testing');
    }

    private function normalizeHost(string $host): string
    {
        $host = strtolower(rtrim($host, '.'));

        if (preg_match('/[^\x20-\x7e]/', $host) && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            $host = $ascii === false ? $host : $ascii;
        }

        return $host;
    }

    private function assertPublicHostname(string $host): void
    {
        $labels = explode('.', $host);

        if (count($labels) < 2 || ! preg_match('/^([a-z]{2,63}|xn--[a-z0-9-]{1,59})$/', end($labels))) {
            throw $this->unsafe('The webhook host must be a public domain name (IP addresses are not allowed).');
        }

        foreach ($labels as $label) {
            if (! preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/', $label)) {
                throw $this->unsafe('The webhook host is not a valid domain name.');
            }
        }

        foreach (self::DENIED_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                throw $this->unsafe('The webhook host points at a private or internal name.');
            }
        }
    }

    private function assertPublicIp(string $ip, string $host): void
    {
        if (self::isBlockedIp($ip)) {
            throw $this->unsafe("{$host} resolves to a private or reserved address.");
        }
    }

    private function unsafe(string $message): UnsafeWebhookDestination
    {
        return new UnsafeWebhookDestination($message);
    }

    /** @param  list<string>  $cidrs */
    private static function inAny(string $bin, array $cidrs, string $family): bool
    {
        self::$packed[$family] ??= array_map(function (string $cidr): array {
            [$base, $bits] = explode('/', $cidr);

            return [inet_pton($base), (int) $bits];
        }, $cidrs);

        foreach (self::$packed[$family] as [$base, $bits]) {
            $bytes = intdiv($bits, 8);
            $rest = $bits % 8;

            if (substr($bin, 0, $bytes) !== substr($base, 0, $bytes)) {
                continue;
            }

            if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($base[$bytes])) >> (8 - $rest)) === 0) {
                return true;
            }
        }

        return false;
    }
}
