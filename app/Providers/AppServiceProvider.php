<?php

namespace App\Providers;

use App\Billing\Support\BillingContext;
use App\Billing\Support\DnsResolver;
use App\Billing\Support\SystemDnsResolver;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(BillingContext::class);
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
    }

    public function boot(): void
    {
        JsonResource::withoutWrapping();

        if (config('billing.webhooks.allow_private_in_test') && $this->app->environment('production')) {
            throw new \LogicException('BILLING_WEBHOOK_ALLOW_PRIVATE must not be enabled in production.');
        }
    }
}
