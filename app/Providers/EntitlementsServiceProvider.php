<?php

namespace App\Providers;

use App\Billing\Services\EntitlementService;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Illuminate\Support\ServiceProvider;

/** Keeps stored entitlements in line with subscriptions: a status change, or an item added, removed or re-priced. */
class EntitlementsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $sync = fn (EntitlementService $service, Subscription $s) => $service->syncAfterCommit($s->customer_id, $s->account_id, (bool) $s->livemode);

        Subscription::created(fn (Subscription $s) => EntitlementService::grantsAccess($s->status) && $sync(app(EntitlementService::class), $s));
        Subscription::updated(fn (Subscription $s) => $s->wasChanged(['status', 'customer_id', 'access_suspended_at']) && $sync(app(EntitlementService::class), $s));
        Subscription::deleted(fn (Subscription $s) => $sync(app(EntitlementService::class), $s));

        $item = function (SubscriptionItem $item) use ($sync): void {
            if ($subscription = Subscription::withoutGlobalScopes()->find($item->subscription_id)) {
                $sync(app(EntitlementService::class), $subscription);
            }
        };

        SubscriptionItem::created($item);
        SubscriptionItem::deleted($item);
        SubscriptionItem::updated(fn (SubscriptionItem $i) => $i->wasChanged('price_id') && $item($i));
    }
}
