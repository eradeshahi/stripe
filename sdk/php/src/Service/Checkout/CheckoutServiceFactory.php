<?php

namespace BillingPlatform\Sdk\Service\Checkout;

use BillingPlatform\Sdk\Service\AbstractServiceFactory;

/** @property-read SessionService $sessions */
class CheckoutServiceFactory extends AbstractServiceFactory
{
    protected array $classMap = ['sessions' => SessionService::class];
}
