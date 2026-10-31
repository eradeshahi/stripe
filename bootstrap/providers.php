<?php

use App\Providers\AppServiceProvider;
use App\Providers\CheckoutServiceProvider;
use App\Providers\ClockServiceProvider;
use App\Providers\DashboardPanelProvider;
use App\Providers\NotificationsServiceProvider;
use App\Providers\SecurityServiceProvider;

return [
    AppServiceProvider::class,
    CheckoutServiceProvider::class,
    ClockServiceProvider::class,
    DashboardPanelProvider::class,
    NotificationsServiceProvider::class,
    SecurityServiceProvider::class,
];
