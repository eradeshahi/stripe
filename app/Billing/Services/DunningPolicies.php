<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\CollectionSchedule;
use App\Billing\Support\Patch;
use App\Http\Rules\Metadata;
use App\Models\BillingSettings;
use App\Models\Customer;
use App\Models\DunningPolicy;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Which collection schedule applies to a subscription: its own dunning policy, else its customer's, else the
 * account's billing settings. The choice is made each time collection runs, so assigning a policy also moves the
 * remaining steps of invoices already in collection; their anchors (grace end, dunning start) stay where they are.
 */
class DunningPolicies
{
    public function __construct(private readonly EventRecorder $events) {}

    /** The account's settings with the applying policy's schedule over them. Never saved. */
    public function settingsFor(?Subscription $subscription): BillingSettings
    {
        $settings = BillingSettings::current();
        $policy = $this->policyFor($subscription);

        if (! $policy) {
            return $settings;
        }

        $effective = (new BillingSettings)->setRawAttributes($settings->getAttributes());
        $effective->fill($policy->only(DunningPolicy::FIELDS));
        $effective->setAttribute('dunning_policy', $policy->id);

        return $effective;
    }

    public function policyFor(?Subscription $subscription): ?DunningPolicy
    {
        if (! $subscription) {
            return null;
        }

        $id = $subscription->dunning_policy
            ?? Customer::withTrashed()->whereKey($subscription->customer_id)->value('dunning_policy');

        return $id ? DunningPolicy::query()->find($id) : null;
    }

    /** The shortest final deadline any schedule of this account has, so a due-invoice scan never misses one. */
    public function shortestMaxDays(): int
    {
        $policies = DunningPolicy::query()->min('dunning_max_days');

        return (int) min(BillingSettings::current()->dunning_max_days, $policies ?? PHP_INT_MAX);
    }

    /** @param  array<string, mixed>  $input */
    public function create(array $input): DunningPolicy
    {
        $base = BillingSettings::current()->only(DunningPolicy::FIELDS);
        $data = $this->validated(array_merge($base, CollectionSchedule::prepare($input)), true);

        return DB::transaction(function () use ($data): DunningPolicy {
            $policy = DunningPolicy::create($data);
            $this->events->record('billing.dunning_policy.created', $policy);

            return $policy;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(DunningPolicy $policy, array $input): DunningPolicy
    {
        $merged = array_merge($policy->only([...DunningPolicy::FIELDS, 'name']), CollectionSchedule::prepare($input));

        if (array_key_exists('metadata', $input)) {
            $merged['metadata'] = $input['metadata'];
        }

        $data = $this->validated($merged, false);

        if (array_key_exists('metadata', $data)) {
            $data['metadata'] = Patch::metadata($policy->metadata, $data['metadata']) ?: null;
        }

        return DB::transaction(function () use ($policy, $data): DunningPolicy {
            $policy->fill($data);

            if ($policy->isDirty()) {
                $previous = collect($policy->getDirty())->map(fn ($_, $key) => $policy->getOriginal($key))->all();
                $policy->save();
                $this->events->record('billing.dunning_policy.updated', $policy, $previous);
            }

            return $policy;
        });
    }

    public function delete(DunningPolicy $policy): void
    {
        $inUse = Subscription::query()->where('dunning_policy', $policy->id)->exists()
            || Customer::withTrashed()->where('dunning_policy', $policy->id)->exists();

        if ($inUse) {
            throw BillingException::state('This dunning policy is still assigned to a customer or subscription; unassign it first.');
        }

        DB::transaction(function () use ($policy): void {
            $policy->delete();
            $this->events->record('billing.dunning_policy.deleted', $policy);
        });
    }

    /**
     * @param  array<string, mixed>  $merged
     * @return array<string, mixed>
     */
    private function validated(array $merged, bool $creating): array
    {
        $data = Validator::make($merged, CollectionSchedule::rules() + [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:100'],
            'metadata' => ['nullable', new Metadata],
        ])->after(function ($validator) use ($merged): void {
            if ($validator->errors()->isEmpty()) {
                CollectionSchedule::check($validator, $merged);
            }
        })->validate();

        if ($creating && array_key_exists('metadata', $data)) {
            $data['metadata'] = Patch::metadata(null, $data['metadata']) ?: null;
        }

        return CollectionSchedule::normalize($data);
    }
}
