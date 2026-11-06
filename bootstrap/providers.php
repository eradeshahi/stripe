<?php

use App\Providers\AppServiceProvider;
use App\Providers\CheckoutServiceProvider;
use App\Providers\ClockServiceProvider;
use App\Providers\DashboardPanelProvider;
use App\Providers\EntitlementsServiceProvider;
use App\Providers\LocalizationServiceProvider;
use App\Providers\NotificationsServiceProvider;
use App\Providers\OnboardingServiceProvider;
use App\Providers\PlatformPanelProvider;
use App\Providers\SecurityServiceProvider;

return [
    AppServiceProvider::class,
    CheckoutServiceProvider::class,
    ClockServiceProvider::class,
    DashboardPanelProvider::class,
    EntitlementsServiceProvider::class,
    LocalizationServiceProvider::class,
    NotificationsServiceProvider::class,
    OnboardingServiceProvider::class,
    PlatformPanelProvider::class,
    SecurityServiceProvider::class,
];
