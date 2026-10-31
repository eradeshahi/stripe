<?php

namespace App\Providers;

use App\Billing\Exports\ExportPolicy;
use App\Billing\Exports\TenantExport;
use App\Billing\Support\BillingContext;
use App\Billing\Support\DnsResolver;
use App\Billing\Support\SystemDnsResolver;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(BillingContext::class);
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
        $this->app->bind(Export::class, TenantExport::class);
    }

    public function boot(): void
    {
        JsonResource::withoutWrapping();
        Gate::policy(TenantExport::class, ExportPolicy::class);

        if ($proxies = config('billing.trusted_proxies')) {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        if (config('billing.webhooks.allow_private_in_test') && $this->app->environment('production')) {
            throw new \LogicException('BILLING_WEBHOOK_ALLOW_PRIVATE must not be enabled in production.');
        }
    }
}
