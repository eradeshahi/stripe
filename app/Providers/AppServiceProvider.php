<?php

namespace App\Providers;

use App\Billing\Support\BillingContext;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(BillingContext::class);
    }

    public function boot(): void
    {
        JsonResource::withoutWrapping();
    }
}
