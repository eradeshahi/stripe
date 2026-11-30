<?php

namespace App\Billing\Services;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Support\BillingContext;
use App\Http\Resources\ActiveEntitlementSummaryResource;
use App\Models\Account;
use App\Models\ActiveEntitlement;
use App\Models\ActiveEntitlementSummary;
use App\Models\Customer;
use App\Models\Feature;
use App\Models\Price;
use App\Models\ProductFeature;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Computes which features a customer has: the active features attached to the products of the prices on the
 * customer's subscriptions that grant access. The result is stored (stable ids, change detection) and every
 * change of the set emits `entitlements.active_entitlement_summary.updated`.
 */
class EntitlementService
{
    /**
     * Subscription statuses that keep access. past_due stays entitled while dunning runs until its access cutoff
     * (access_suspended_at); unpaid, paused, incomplete and ended lose it.
     */
    public const ACCESS_STATUSES = [SubscriptionStatus::Active, SubscriptionStatus::Trialing, SubscriptionStatus::PastDue];

    public const EVENT = 'entitlements.active_entitlement_summary.updated';

    public function __construct(private readonly EventRecorder $events) {}

    public static function grantsAccess(?SubscriptionStatus $status): bool
    {
        return $status !== null && in_array($status, self::ACCESS_STATUSES, true);
    }

    /** @return list<string> */
    public function entitledFeatureIds(Customer $customer): array
    {
        $subscriptions = Subscription::query()->where('customer_id', $customer->id)->whereIn('status', $this->accessStatuses())->whereNull('access_suspended_at')->select('id');

        return $this->featuresOfSubscriptions($subscriptions)->where('active', true)->pluck('id')->all();
    }

    /** Brings the stored entitlements of one customer in line with their subscriptions. Returns whether the set changed. */
    public function sync(Customer $customer, bool $emit = true): bool
    {
        return DB::transaction(function () use ($customer, $emit): bool {
            // Serializes concurrent syncs of one customer.
            Customer::withTrashed()->whereKey($customer->id)->lockForUpdate()->first();

            // A locking read sees rows committed after an enclosing transaction's snapshot, so no insert collides.
            $stored = ActiveEntitlement::query()->where('customer_id', $customer->id)->lockForUpdate()->with('feature')->get();
            $wanted = $this->entitledFeatureIds($customer);
            $gone = $stored->reject(fn (ActiveEntitlement $e) => in_array($e->feature_id, $wanted, true));
            $added = array_values(array_diff($wanted, $stored->pluck('feature_id')->all()));

            if ($gone->isEmpty() && $added === []) {
                return false;
            }

            $gone->each->delete();

            foreach ($added as $featureId) {
                ActiveEntitlement::create(['customer_id' => $customer->id, 'feature_id' => $featureId]);
            }

            if ($emit) {
                $current = ActiveEntitlement::query()->where('customer_id', $customer->id)->with('feature')->get();

                $this->events->record(
                    self::EVENT,
                    ActiveEntitlementSummary::of($customer, $current),
                    ['entitlements' => ActiveEntitlementSummaryResource::list($customer->id, $stored)],
                );
            }

            return true;
        });
    }

    /** Re-syncs every customer a feature touches: those holding it now and those whose subscriptions could grant it. */
    public function syncFeature(Feature $feature): void
    {
        $holders = ActiveEntitlement::query()->where('feature_id', $feature->id)->pluck('customer_id');

        $products = ProductFeature::query()->where('feature_id', $feature->id)->select('product_id');
        $items = SubscriptionItem::query()->whereIn('price_id', Price::query()->whereIn('product_id', $products)->select('id'))->select('subscription_id');
        $candidates = Subscription::query()->whereIn('status', $this->accessStatuses())->whereNull('access_suspended_at')->whereIn('id', $items)->pluck('customer_id');

        $holders->merge($candidates)->unique()->chunk(200)->each(
            fn ($ids) => Customer::withTrashed()->whereIn('id', $ids)->get()->each(fn (Customer $customer) => $this->sync($customer)),
        );
    }

    /**
     * Customers whose stored set may differ from the computed one: those holding entitlements or with a subscription
     * that grants access. Everyone else has, and should have, nothing.
     *
     * @return Builder<Customer>
     */
    public function syncCandidates(): Builder
    {
        return Customer::withTrashed()->where(fn (Builder $q) => $q
            ->whereIn('id', ActiveEntitlement::query()->select('customer_id'))
            ->orWhereIn('id', Subscription::query()->whereIn('status', $this->accessStatuses())->select('customer_id')));
    }

    /**
     * Sync after the surrounding transaction commits, so the computation sees the final state of a multi-step change.
     * A failure here must not fail the operation that triggered it: `billing:sync-entitlements` repairs the set.
     */
    public function syncAfterCommit(string $customerId, string $accountId, bool $livemode): void
    {
        DB::afterCommit(function () use ($customerId, $accountId, $livemode): void {
            try {
                $context = app(BillingContext::class);
                $run = function () use ($customerId): void {
                    if ($customer = Customer::withTrashed()->find($customerId)) {
                        $this->sync($customer);
                    }
                };

                if ($context->active() && $context->accountId() === $accountId && $context->livemode() === $livemode) {
                    $run();
                } elseif ($account = Account::find($accountId)) {
                    $context->runAs($account, $livemode, $run);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * @param  Builder<Subscription>  $subscriptions  selecting ids
     * @return Builder<Feature>
     */
    private function featuresOfSubscriptions($subscriptions)
    {
        $prices = SubscriptionItem::query()->whereIn('subscription_id', $subscriptions)->select('price_id');
        $products = Price::query()->whereIn('id', $prices)->select('product_id');

        return Feature::query()->whereIn('id', ProductFeature::query()->whereIn('product_id', $products)->select('feature_id'));
    }

    /** @return list<string> */
    private function accessStatuses(): array
    {
        return array_map(fn (SubscriptionStatus $status) => $status->value, self::ACCESS_STATUSES);
    }
}
