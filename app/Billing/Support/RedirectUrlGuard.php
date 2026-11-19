<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;

/**
 * Caller-supplied redirect targets (checkout success/cancel, portal return). An attacker holding a leaked secret key
 * must not be able to turn our hosted pages into an open redirect: https in live mode, no credentials in the URL, and
 * optionally only hosts the account whitelisted in settings.allowed_redirect_hosts.
 */
final class RedirectUrlGuard
{
    public function __construct(private readonly BillingContext $context) {}

    public function assert(?string $url, string $param): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        // Browsers read a backslash as a slash, parse_url() as part of the host: "https://evil.com\.shop.example.com".
        $parts = strlen($url) <= 2048 && ! preg_match('/[\s\x00-\x1f\\\\]/', $url) ? parse_url(str_replace(['{', '}'], '', $url)) : false;
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));

        if (! $parts || ! in_array($scheme, ['http', 'https'], true) || ! preg_match('/^[a-z0-9.:-]+$/', $host) || isset($parts['user']) || isset($parts['pass'])) {
            throw BillingException::invalid('Not a valid URL: :param.', $param, replace: ['param' => $param]);
        }

        if ($scheme === 'http' && ($this->context->livemode() || ! $this->isLocal($host))) {
            throw BillingException::invalid(':param must use https.', $param, replace: ['param' => $param]);
        }

        $allowed = array_values(array_filter(array_map('strtolower', (array) ($this->context->account()->settings['allowed_redirect_hosts'] ?? []))));

        // Our own hosted pages (payment link confirmation) are always a valid target.
        $own = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        if ($allowed !== [] && $host !== $own && ! $this->hostAllowed($host, $allowed)) {
            throw BillingException::invalid("The host of :param is not in this account's allowed redirect hosts.", $param, replace: ['param' => $param]);
        }

        return $url;
    }

    private function isLocal(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
    }

    /** @param  list<string>  $allowed  exact hosts, or "*.example.com" for subdomains */
    private function hostAllowed(string $host, array $allowed): bool
    {
        foreach ($allowed as $pattern) {
            if ($pattern === $host || (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1)))) {
                return true;
            }
        }

        return false;
    }
}
