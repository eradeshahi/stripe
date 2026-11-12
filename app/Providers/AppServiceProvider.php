<?php

namespace App\Providers;

use App\Billing\Exports\ExportPolicy;
use App\Billing\Exports\TenantExport;
use App\Billing\Services\MetricsSnapshots;
use App\Billing\Support\BillingContext;
use App\Billing\Support\DnsResolver;
use App\Billing\Support\SystemDnsResolver;
use App\Billing\Support\TransactionGuard;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Mail\Markdown;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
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
        // Names and other values in customer emails must stay text: "[Pay here](https://...)" in a name is not a link.
        Markdown::withSecuredEncoding();
        Gate::policy(TenantExport::class, ExportPolicy::class);

        foreach ([Subscription::class, SubscriptionItem::class, Invoice::class] as $model) {
            $model::saved(fn ($row) => MetricsSnapshots::bump($row->account_id, (bool) $row->livemode));
            $model::deleted(fn ($row) => MetricsSnapshots::bump($row->account_id, (bool) $row->livemode));
        }

        // Customer, subscription and item discounts change MRR; invoice-level ones do not.
        $discountWrite = function (Discount $row): void {
            if ($row->invoice_id === null && $row->invoice_item_id === null) {
                MetricsSnapshots::bump($row->account_id, (bool) $row->livemode);
            }
        };
        Discount::saved($discountWrite);
        Discount::deleted($discountWrite);

        // Workers only (the sync queue runs jobs inside the caller's transaction, e.g. a test's).
        Event::listen(Looping::class, fn () => TransactionGuard::reset(force: true));
        Event::listen(JobExceptionOccurred::class, fn () => TransactionGuard::reset());

        if ($proxies = config('billing.trusted_proxies')) {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        if (config('billing.webhooks.allow_private_in_test') && $this->app->environment('production')) {
            throw new \LogicException('BILLING_WEBHOOK_ALLOW_PRIVATE must not be enabled in production.');
        }
    }
}
