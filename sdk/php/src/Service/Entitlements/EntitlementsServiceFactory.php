<?php

namespace BillingPlatform\Sdk\Service\Entitlements;

use BillingPlatform\Sdk\Service\AbstractServiceFactory;

/**
 * @property-read FeatureService $features
 * @property-read ActiveEntitlementService $activeEntitlements
 */
class EntitlementsServiceFactory extends AbstractServiceFactory
{
    protected array $classMap = [
        'features' => FeatureService::class,
        'activeEntitlements' => ActiveEntitlementService::class,
    ];
}
