<?php

namespace BillingPlatform\Sdk\Service\BillingPortal;

use BillingPlatform\Sdk\Service\AbstractServiceFactory;

/**
 * @property-read SessionService $sessions
 * @property-read ConfigurationService $configurations
 */
class BillingPortalServiceFactory extends AbstractServiceFactory
{
    protected array $classMap = [
        'sessions' => SessionService::class,
        'configurations' => ConfigurationService::class,
    ];
}
