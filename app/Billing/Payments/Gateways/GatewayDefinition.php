<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Payments\Providers\SandboxProvider;

/** What a driver is: returned by GatewayDriver::definition(), never depends on a connection. */
final readonly class GatewayDefinition
{
    /**
     * @param  list<CredentialField>  $credentials
     * @param  list<string>|null  $currencies  lowercase ISO codes the gateway collects; null = any
     * @param  array<string, int>  $minimumAmounts  smallest amount per currency, in our minor units
     * @param  list<GatewayCapability>  $capabilities
     * @param  bool  $sandbox  the gateway has an official sandbox the driver uses in test mode. Without one, test-mode
     *                         connections are served by the built-in simulator and never reach the gateway.
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $credentials = [],
        public ?array $currencies = null,
        public array $minimumAmounts = [],
        public array $capabilities = [],
        public ?string $description = null,
        public bool $sandbox = false,
    ) {}

    public function supports(GatewayCapability $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    public function supportsCurrency(string $currency): bool
    {
        return $this->currencies === null || in_array(strtolower($currency), $this->currencies, true);
    }

    public function minimum(string $currency): int
    {
        return $this->minimumAmounts[strtolower($currency)] ?? 1;
    }

    public function field(string $name): ?CredentialField
    {
        foreach ($this->credentials as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    /** @return list<string> the credentials webhook registration fills */
    public function registrationFields(): array
    {
        return array_values(array_map(fn (CredentialField $f) => $f->name, array_filter($this->credentials, fn (CredentialField $f) => $f->fromRegistration)));
    }

    /** @return array<string, mixed> the API shape (GET /v1/payment_gateways/drivers) */
    public function toArray(): array
    {
        return [
            'object' => 'payment_gateway_driver',
            'id' => $this->key,
            'label' => $this->label,
            'description' => $this->description,
            'credentials' => array_map(fn (CredentialField $field) => $field->toArray(), $this->credentials),
            'currencies' => $this->currencies,
            'minimum_amounts' => (object) $this->minimumAmounts,
            'capabilities' => array_map(fn (GatewayCapability $c) => $c->value, $this->capabilities),
            'test_mode' => SandboxProvider::simulates($this) ? 'simulated' : 'gateway_sandbox',
        ];
    }
}
