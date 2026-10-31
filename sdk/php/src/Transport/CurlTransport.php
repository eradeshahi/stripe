<?php

namespace BillingPlatform\Sdk\Transport;

use BillingPlatform\Sdk\Exception\ApiConnectionException;
use RuntimeException;

/** The default transport: one curl handle per request, no redirects, TLS verification on. */
final class CurlTransport implements TransportInterface
{
    /** @param  array<int, mixed>  $curlOptions  extra CURLOPT_* values applied last (proxy, CA bundle, ...) */
    public function __construct(private readonly array $curlOptions = [])
    {
        if (! extension_loaded('curl')) {
            throw new RuntimeException('The billing SDK needs the curl extension (or pass your own transport).');
        }
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $headers = [];
        $lines = [];

        foreach ($request->headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        // No "Expect: 100-continue" round trip for larger bodies.
        $lines[] = 'Expect:';

        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT_MS => (int) ($request->timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($request->connectTimeout * 1000),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    $headers[$name] = isset($headers[$name]) ? $headers[$name].', '.trim($value) : trim($value);
                }

                return strlen($line);
            },
        ]);

        // A write without parameters still sends a body ("Content-Length: 0"): proxies answer 411 otherwise.
        if ($request->body !== null || $request->method !== 'GET') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request->body ?? '');
        }

        foreach ($this->curlOptions as $option => $value) {
            curl_setopt($handle, $option, $value);
        }

        $body = curl_exec($handle);

        if ($body === false) {
            $message = curl_error($handle) ?: 'unknown error';
            $code = curl_errno($handle);

            throw new ApiConnectionException("Could not connect to {$request->url}: {$message} (curl error {$code}).", $code);
        }

        return new HttpResponse((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $headers, (string) $body);
    }
}
