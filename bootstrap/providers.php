<?php

use App\Providers\AppServiceProvider;
use App\Providers\CheckoutServiceProvider;
use App\Providers\ClockServiceProvider;
use App\Providers\DashboardPanelProvider;
use App\Providers\NotificationsServiceProvider;

return [
    AppServiceProvider::class,
    CheckoutServiceProvider::class,
    ClockServiceProvider::class,
    DashboardPanelProvider::class,
    NotificationsServiceProvider::class,
];
