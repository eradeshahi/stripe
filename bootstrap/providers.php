<?php

use App\Providers\AppServiceProvider;
use App\Providers\ClockServiceProvider;

return [
    AppServiceProvider::class,
    App\Providers\CheckoutServiceProvider::class,
    ClockServiceProvider::class,
    App\Providers\DashboardPanelProvider::class,
];
