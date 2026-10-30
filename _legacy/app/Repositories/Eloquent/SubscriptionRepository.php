<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Subscription;
use App\Repositories\Contracts\SubscriptionRepositoryInterface;
use App\Support\DTOs\SubscriptionData;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

final class SubscriptionRepository implements SubscriptionRepositoryInterface
{
    public function create(SubscriptionData $data): Subscription
    {
        $subscription = Subscription::query()->create([
            'customer_id' => $data->customerId(),
            'plan_id' => $data->planId(),
            'status' => $data->status(),
            'starts_at' => now(),
            'trial_ends_at' => $data->trialEndsAt(),
            'billing_cycle_anchor' => $data->billingCycleAnchor(),
            'metadata' => $data->metadata(),
        ]);

        return $subscription;
    }

    public function update(Subscription $subscription, SubscriptionData $data): Subscription
    {
        $subscription->fill([
            'plan_id' => $data->planId(),
            'status' => $data->status(),
            'trial_ends_at' => $data->trialEndsAt(),
            'billing_cycle_anchor' => $data->billingCycleAnchor(),
            'metadata' => $data->metadata(),
        ]);

        $subscription->save();

        return $subscription;
    }

    public function findById(string $id): ?Subscription
    {
        return Subscription::query()
            ->with(['plan', 'customer', 'items', 'invoices'])
            ->find($id);
    }

    /**
     * @param array<string, mixed> $filters
     */
    public function paginate(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $builder = Subscription::query()->with(['plan', 'customer']);

        $builder = $this->applyFilters($builder, $filters);

        return $builder->paginate($perPage);
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function applyFilters(Builder $builder, array $filters): Builder
    {
        if (isset($filters['status'])) {
            $builder->where('status', $filters['status']);
        }

        if (isset($filters['customer_id'])) {
            $builder->where('customer_id', $filters['customer_id']);
        }

        if (isset($filters['plan_id'])) {
            $builder->where('plan_id', $filters['plan_id']);
        }

        return $builder;
    }
}

