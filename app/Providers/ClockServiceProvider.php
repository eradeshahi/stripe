<?php

namespace App\Providers;

use App\Billing\Support\Clock;
use App\Billing\Support\ClockScope;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Illuminate\Support\ServiceProvider;

class ClockServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Clock::class);
    }

    public function boot(): void
    {
        foreach ([Subscription::class, Invoice::class, SubscriptionSchedule::class, Quote::class] as $model) {
            if (class_exists($model)) {
                $model::addGlobalScope(new ClockScope);
            }
        }
    }
}
