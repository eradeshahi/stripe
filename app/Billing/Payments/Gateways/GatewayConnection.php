<?php

namespace App\Billing\Payments\Gateways;

use App\Security\SecureUrl;
use SensitiveParameter;

/**
 * What a driver instance is bound to: one merchant's connection (a PaymentGateway row, id pgw_...) or the
 * env-configured platform provider (id null). Credentials are decrypted here and must never be logged or returned.
 */
final readonly class GatewayConnection
{
    /** @param  array<string, mixed>  $credentials */
    public function __construct(
        public string $driver,
        public bool $livemode,
        #[SensitiveParameter] private array $credentials = [],
        public ?string $id = null,
        public ?string $accountId = null,
    ) {}

    public function credential(string $name): ?string
    {
        $value = $this->credentials[$name] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /** @return array<string, mixed> */
    public function credentials(): array
    {
        return $this->credentials;
    }

    public function isPlatform(): bool
    {
        return $this->id === null;
    }

    /** Where the gateway must send webhooks; shown to the merchant to register at the gateway. */
    public function webhookUrl(): string
    {
        return $this->id === null
            ? SecureUrl::route('webhooks.payments', ['provider' => $this->driver])
            : SecureUrl::route('webhooks.gateways', ['gateway' => $this->id]);
    }

    public function __debugInfo(): array
    {
        return ['driver' => $this->driver, 'livemode' => $this->livemode, 'id' => $this->id, 'credentials' => '[hidden]'];
    }
}
