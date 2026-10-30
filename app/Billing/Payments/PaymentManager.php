<?php

namespace App\Billing\Payments;

use App\Billing\Payments\Providers\ExternalGatewayProvider;
use App\Billing\Payments\Providers\FakeProvider;
use App\Billing\Support\BillingContext;
use Illuminate\Support\Manager;
use InvalidArgumentException;

class PaymentManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return $this->config->get('billing.payments.default');
    }

    /** @return list<string> */
    public function available(): array
    {
        return array_values(array_filter(
            array_keys($this->config->get('billing.payments.providers', [])),
            fn (string $name) => $name !== 'fake' || ! $this->container->isProduction(),
        ));
    }

    /**
     * Drivers are mode-aware: live credentials sit at the provider's top level, test credentials under its
     * `test` key. In production a test-mode request never falls back to the live credentials.
     *
     * @param  string|null  $driver
     */
    public function driver($driver = null, ?bool $livemode = null): PaymentProvider
    {
        $driver ??= $this->getDefaultDriver();
        $livemode ??= $this->container->make(BillingContext::class)->livemode();

        if ($driver === 'fake') {
            abort_if($this->container->isProduction(), 404);

            return new FakeProvider($this->config->get('billing.payments.providers.fake', []));
        }

        $config = $this->config->get("billing.payments.providers.{$driver}");

        if ($driver !== 'external' || ! is_array($config)) {
            throw new InvalidArgumentException("Driver [{$driver}] not supported.");
        }

        return new ExternalGatewayProvider($this->configFor($config, $livemode) + ['livemode' => $livemode]);
    }

    public function guard(): CallbackGuard
    {
        return new CallbackGuard((int) $this->config->get('billing.payments.callback_tolerance_seconds', 300));
    }

    /** @return array<string, mixed> */
    private function configFor(array $config, bool $livemode): array
    {
        $test = array_filter((array) ($config['test'] ?? []), fn ($value) => filled($value));
        unset($config['test']);

        if ($livemode) {
            return $config;
        }

        if ($test !== []) {
            return $test + $config;
        }

        return $this->container->isProduction()
            ? ['endpoint' => null, 'token' => null, 'webhook_secret' => null] + $config
            : $config;
    }
}
