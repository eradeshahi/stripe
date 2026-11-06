<?php

namespace App\Billing\Payments\Gateways;

/** Where createPayment() sends the customer: a GET url, or a POST form (url + fields) as Shaparak banks need. */
final readonly class PaymentRedirect
{
    /** @param  array<string, string>  $fields */
    private function __construct(public string $url, public string $method, public array $fields = []) {}

    public static function get(string $url): self
    {
        return new self($url, 'GET');
    }

    /** @param  array<string, scalar>  $fields */
    public static function post(string $url, array $fields): self
    {
        return new self($url, 'POST', array_map(fn ($value) => (string) $value, $fields));
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    /** https only in production; http is allowed elsewhere for local gateways. */
    public function isSafe(): bool
    {
        $schemes = app()->isProduction() ? ['https'] : ['https', 'http'];

        return in_array(strtolower((string) parse_url($this->url, PHP_URL_SCHEME)), $schemes, true)
            && filled(parse_url($this->url, PHP_URL_HOST));
    }

    /** @return array{method: string, url: string, fields: array<string, string>} */
    public function toArray(): array
    {
        return ['method' => $this->method, 'url' => $this->url, 'fields' => $this->fields];
    }

    /** @param  array<string, mixed>|null  $data */
    public static function fromArray(?array $data): ?self
    {
        if (! is_string($data['url'] ?? null)) {
            return null;
        }

        return ($data['method'] ?? 'GET') === 'POST' ? self::post($data['url'], (array) ($data['fields'] ?? [])) : self::get($data['url']);
    }
}
