<?php

namespace BillingPlatform\Sdk\Service\Tax;

use BillingPlatform\Sdk\Service\AbstractServiceFactory;

/**
 * @property-read SettingsService $settings
 * @property-read RegistrationService $registrations
 */
class TaxServiceFactory extends AbstractServiceFactory
{
    protected array $classMap = [
        'settings' => SettingsService::class,
        'registrations' => RegistrationService::class,
    ];
}
