<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Payments\Providers\SandboxProvider;
use InvalidArgumentException;

/** Installed drivers: config('billing.payments.drivers') maps a key to a GatewayDriver class. */
class GatewayRegistry
{
    /** @return array<string, class-string<GatewayDriver>> */
    public function classes(): array
    {
        return array_filter(
            (array) config('billing.payments.drivers', []),
            fn ($class, $key) => is_string($key) && is_string($class) && is_subclass_of($class, GatewayDriver::class),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    public function has(string $key): bool
    {
        return isset($this->classes()[$key]);
    }

    public function definition(string $key): ?GatewayDefinition
    {
        $class = $this->classes()[$key] ?? null;

        return $class ? $class::definition() : null;
    }

    /** @return array<string, GatewayDefinition> */
    public function definitions(): array
    {
        return array_map(fn (string $class) => $class::definition(), $this->classes());
    }

    public function make(GatewayConnection $connection): GatewayDriver
    {
        $class = $this->classes()[$connection->driver] ?? throw new InvalidArgumentException("Payment gateway driver [{$connection->driver}] is not installed.");

        if ($class::definition()->key !== $connection->driver) {
            throw new InvalidArgumentException("Driver [{$class}] must be registered under its definition key.");
        }

        // A test-mode connection of a gateway without a sandbox never reaches the gateway.
        if (! $connection->livemode && SandboxProvider::simulates($class::definition())) {
            return new SandboxProvider($connection);
        }

        return app()->makeWith($class, ['connection' => $connection]);
    }
}
