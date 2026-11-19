<?php

namespace App\Billing\Payments;

use App\Billing\Payments\Gateways\GatewayConnection;
use App\Billing\Payments\Gateways\GatewayDriver;
use App\Billing\Payments\Providers\ExternalGatewayProvider;
use App\Billing\Payments\Providers\FakeProvider;
use App\Billing\Payments\Providers\SandboxProvider;
use App\Billing\Support\BillingContext;
use Illuminate\Support\Manager;
use InvalidArgumentException;

/**
 * The platform providers: env-configured drivers shared by every account (`external`, and `fake` outside
 * production), the fallback when an account has no connection of its own. They use the same GatewayDriver contract.
 */
class PaymentManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return $this->config->get('billing.payments.default');
    }

    /** @return list<string> */
    public function available(): array
    {
        return array_values(array_unique([...array_filter(
            array_keys($this->config->get('billing.payments.providers', [])),
            fn (string $name) => $name !== 'fake' || ! $this->container->isProduction(),
        ), SandboxProvider::KEY]));
    }

    /** The provider a mode falls back to: in test mode the simulator whenever the configured default cannot collect. */
    public function defaultFor(bool $livemode): string
    {
        $default = $this->getDefaultDriver();

        return ! $livemode && ! $this->usable($default, false) ? SandboxProvider::KEY : $default;
    }

    /**
     * Drivers are mode-aware: live credentials sit at the provider's top level, test credentials under its
     * `test` key. Outside a developer's machine a test-mode request never falls back to the live credentials.
     *
     * @param  string|null  $driver
     */
    public function driver($driver = null, ?bool $livemode = null): GatewayDriver
    {
        $livemode ??= $this->container->make(BillingContext::class)->livemode();
        $driver ??= $this->defaultFor($livemode);

        if ($driver === SandboxProvider::KEY) {
            return new SandboxProvider(new GatewayConnection(SandboxProvider::KEY, $livemode, []));
        }

        if ($driver === 'fake') {
            abort_if($this->container->isProduction(), 404);

            return new FakeProvider(new GatewayConnection('fake', $livemode, $this->config->get('billing.payments.providers.fake', [])));
        }

        $config = $this->config->get("billing.payments.providers.{$driver}");

        if ($driver !== 'external' || ! is_array($config)) {
            throw new InvalidArgumentException("Driver [{$driver}] not supported.");
        }

        return new ExternalGatewayProvider(new GatewayConnection('external', $livemode, $this->configFor($config, $livemode)));
    }

    /** Whether the provider can take payments in that mode: `fake` outside production, `external` once its endpoint is set. */
    public function configured(?string $name = null, ?bool $livemode = null): bool
    {
        $livemode ??= $this->container->make(BillingContext::class)->livemode();

        return $this->usable($name ?? $this->defaultFor($livemode), $livemode);
    }

    /** `sandbox` in test mode only, `fake` outside production, `external` once its endpoint is set for the mode. */
    private function usable(string $name, bool $livemode): bool
    {
        if ($name === SandboxProvider::KEY) {
            return ! $livemode;
        }

        if (! in_array($name, $this->available(), true)) {
            return false;
        }

        $driver = $this->driver($name, $livemode);

        return ! $driver instanceof ExternalGatewayProvider || $driver->configured();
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

        // Only a developer's machine may reuse the one configured endpoint for test mode: a server named "staging"
        // or "prod" must never send test payments to the live endpoint.
        return $this->container->environment('local', 'testing')
            ? $test + $config
            : $test + ['endpoint' => null, 'token' => null, 'webhook_secret' => null] + $config;
    }
}
