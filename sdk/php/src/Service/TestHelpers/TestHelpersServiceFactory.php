<?php

namespace BillingPlatform\Sdk\Service\TestHelpers;

use BillingPlatform\Sdk\Service\AbstractServiceFactory;

/** @property-read TestClockService $testClocks */
class TestHelpersServiceFactory extends AbstractServiceFactory
{
    protected array $classMap = ['testClocks' => TestClockService::class];
}
