<?php

namespace BillingPlatform\Sdk\Transport;

final class HttpResponse
{
    /** @var array<string, string> */
    public readonly array $headers;

    /** @param  array<string, string|list<string>>  $headers  names are lower-cased, repeated headers joined with ", " */
    public function __construct(public readonly int $status, array $headers = [], public readonly string $body = '')
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : $value;
        }

        $this->headers = $normalized;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function requestId(): ?string
    {
        return $this->header('request-id');
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
