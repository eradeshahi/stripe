<?php

namespace App\Billing\Payments;

use App\Billing\Payments\Providers\ExternalGatewayProvider;
use App\Billing\Payments\Providers\FakeProvider;
use Illuminate\Support\Manager;

/**
 * @method PaymentProvider driver(?string $driver = null)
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
        return array_values(array_filter(
            array_keys($this->config->get('billing.payments.providers', [])),
            fn (string $name) => $name !== 'fake' || ! $this->container->isProduction(),
        ));
    }

    public function guard(): CallbackGuard
    {
        return new CallbackGuard((int) $this->config->get('billing.payments.callback_tolerance_seconds', 300));
    }

    protected function createExternalDriver(): PaymentProvider
    {
        return new ExternalGatewayProvider($this->config->get('billing.payments.providers.external'));
    }

    protected function createFakeDriver(): PaymentProvider
    {
        abort_if($this->container->isProduction(), 404);

        return new FakeProvider($this->config->get('billing.payments.providers.fake', []));
    }
}
