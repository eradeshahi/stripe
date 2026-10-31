<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\Service\AbstractServiceFactory;

/**
 * @property-read MeterService $meters
 * @property-read MeterEventService $meterEvents
 * @property-read MeterEventAdjustmentService $meterEventAdjustments
 */
class BillingServiceFactory extends AbstractServiceFactory
{
    protected array $classMap = [
        'meters' => MeterService::class,
        'meterEvents' => MeterEventService::class,
        'meterEventAdjustments' => MeterEventAdjustmentService::class,
    ];
}
