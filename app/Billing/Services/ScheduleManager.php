<?php

namespace App\Billing\Services;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Patch;
use App\Billing\Support\SchedulePhases;
use App\Http\Resources\SubscriptionScheduleResource;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** API-facing operations on schedules: create, update, release, cancel. */
class ScheduleManager
{
    private const MAX_OPEN_PER_CUSTOMER = 500;

    public function __construct(
        private readonly SchedulePhases $phases,
        private readonly ScheduleRunner $runner,
        private readonly SchedulePhaseApplier $applier,
        private readonly SubscriptionService $subscriptions,
        private readonly EventRecorder $events,
    ) {}

    /**
     * @param  array<string, mixed>  $data  start_date ("now"|ts), end_behavior, phases, default_settings, metadata
     */
    public function create(Customer $customer, array $data): SubscriptionSchedule
    {
        $now = CarbonImmutable::createFromTimestampUTC(CarbonImmutable::now()->getTimestamp());
        $specs = array_values($data['phases'] ?? []);
        $start = $this->startDate($data['start_date'] ?? $specs[0]['start_date'] ?? null, $now);
        $built = $this->phases->build($specs, $start, customerCurrency: $customer->currency);

        if ($customer->currency && $customer->currency !== $built['currency']) {
            throw BillingException::invalid('Customer is billed in :currency, not :requested.', 'phases', replace: ['currency' => $customer->currency, 'requested' => $built['currency']]);
        }

        $this->assertCapacity($customer);

        return DB::transaction(function () use ($customer, $data, $start, $now, $built): SubscriptionSchedule {
            $schedule = SubscriptionSchedule::create([
                'customer_id' => $customer->id,
                'status' => SubscriptionSchedule::NOT_STARTED,
                'end_behavior' => $data['end_behavior'] ?? 'release',
                'currency' => $built['currency'],
                'default_settings' => $this->defaults($data['default_settings'] ?? null),
                'start_date' => $start,
                'metadata' => $this->metadata($data['metadata'] ?? null),
            ]);

            foreach ($built['phases'] as $row) {
                $schedule->phases()->create($row);
            }

            $schedule->load('phases');

            if ($start->lessThanOrEqualTo($now)) {
                $this->runner->start($schedule);
            }

            $this->events->record('subscription_schedule.created', $schedule->refresh());

            return $schedule;
        });
    }

    /** Wraps a running subscription in a one-phase schedule that mirrors it. */
    public function fromSubscription(Subscription $subscription): SubscriptionSchedule
    {
        return DB::transaction(function () use ($subscription): SubscriptionSchedule {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);

            if ($subscription->schedule_id) {
                throw new BillingException('Subscription :id already has a schedule.', param: 'from_subscription', errorCode: 'subscription_has_schedule', replace: ['id' => $subscription->id]);
            }

            if (! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
                throw BillingException::invalid('Only active or trialing subscriptions can be turned into a schedule.', 'from_subscription');
            }

            $subscription->load('items');
            $discounts = Discount::query()->where('subscription_id', $subscription->id)->with('coupon')->get();

            $schedule = SubscriptionSchedule::create([
                'customer_id' => $subscription->customer_id,
                'subscription_id' => $subscription->id,
                'status' => SubscriptionSchedule::ACTIVE,
                'end_behavior' => 'release',
                'currency' => $subscription->currency,
                'start_date' => $subscription->current_period_start,
                'current_phase_position' => 0,
            ]);

            $schedule->phases()->create([
                'position' => 0,
                'start_date' => $subscription->current_period_start,
                'end_date' => $subscription->current_period_end,
                'items' => $subscription->items->map(fn ($item) => [
                    'price' => $item->price_id,
                    'quantity' => $item->quantity,
                    'metadata' => $item->metadata ?? [],
                    'tax_rates' => $item->tax_rates ?? [],
                    'discounts' => $this->discountSpecs($discounts->where('subscription_item_id', $item->id)),
                ])->all(),
                'discounts' => $this->discountSpecs($discounts->filter(fn ($d) => $d->subscription_item_id === null)),
                'collection_method' => $subscription->collection_method->value,
                'days_until_due' => $subscription->days_until_due,
                'default_payment_method' => $subscription->default_payment_method,
                'default_tax_rates' => $subscription->default_tax_rates,
                'description' => $subscription->description,
                'trial_end' => $subscription->trial_end?->isFuture() ? $subscription->trial_end : null,
                'proration_behavior' => 'create_prorations',
            ]);

            $subscription->update(['schedule_id' => $schedule->id]);
            $this->events->record('customer.subscription.updated', $subscription, ['schedule' => null]);
            $this->events->record('subscription_schedule.created', $schedule->refresh());

            return $schedule;
        });
    }

    /**
     * @param  array<string, mixed>  $data  phases, end_behavior, default_settings, metadata, proration_behavior
     */
    public function update(SubscriptionSchedule $schedule, array $data): SubscriptionSchedule
    {
        return DB::transaction(function () use ($schedule, $data): SubscriptionSchedule {
            $schedule = SubscriptionSchedule::query()->lockForUpdate()->findOrFail($schedule->id);

            if (! $schedule->isUpdatable()) {
                throw new BillingException('Schedule :id is :status and cannot be updated.', errorCode: 'schedule_not_updatable', replace: ['id' => $schedule->id, 'status' => $schedule->status]);
            }

            $schedule->load('phases');
            $before = (new SubscriptionScheduleResource($schedule))->resolve();
            $oldCurrent = $schedule->currentPhase();
            $oldDefaults = $schedule->default_settings;
            $attributes = [];

            if (array_key_exists('default_settings', $data)) {
                $attributes['default_settings'] = $this->defaults($data['default_settings'], $oldDefaults);
            }

            if (isset($data['end_behavior'])) {
                $attributes['end_behavior'] = $data['end_behavior'];
            }

            if (array_key_exists('metadata', $data)) {
                $attributes['metadata'] = Patch::metadata($schedule->metadata, $data['metadata']) ?: null;
            }

            if (! empty($data['phases'])) {
                $attributes += $this->replacePhases($schedule, array_values($data['phases']));
            }

            $schedule->update($attributes);
            $schedule->unsetRelation('phases')->load('phases');

            $subscription = $schedule->subscription_id ? Subscription::query()->lockForUpdate()->find($schedule->subscription_id) : null;
            $newCurrent = $schedule->currentPhase();

            if ($subscription && $oldCurrent && $newCurrent) {
                $this->applier->change(
                    $subscription,
                    $oldCurrent,
                    $oldDefaults,
                    $newCurrent,
                    $schedule->default_settings,
                    $data['proration_behavior'] ?? 'create_prorations',
                );
                $this->applier->syncCancelDate($schedule, $subscription->refresh());
            }

            $previous = Patch::previous($before, (new SubscriptionScheduleResource($schedule->refresh()->load('phases')))->resolve());

            if ($previous !== []) {
                $this->events->record('subscription_schedule.updated', $schedule, $previous);
            }

            return $schedule;
        });
    }

    /** Detaches the subscription; it carries on with the current phase's configuration. */
    public function release(SubscriptionSchedule $schedule, bool $preserveCancelDate = false): SubscriptionSchedule
    {
        return DB::transaction(function () use ($schedule, $preserveCancelDate): SubscriptionSchedule {
            $schedule = SubscriptionSchedule::query()->lockForUpdate()->findOrFail($schedule->id);

            if ($schedule->status !== SubscriptionSchedule::ACTIVE) {
                throw new BillingException('Only an active schedule can be released.', errorCode: 'schedule_not_releasable');
            }

            $subscription = Subscription::query()->lockForUpdate()->findOrFail($schedule->subscription_id);
            $this->applier->detach($subscription, keepCancelDate: ! $schedule->manages_cancel_at || $preserveCancelDate);

            $schedule->phases()->where('position', '>', $schedule->current_phase_position)->delete();
            $schedule->update([
                'status' => SubscriptionSchedule::RELEASED,
                'released_at' => CarbonImmutable::now(),
                'released_subscription_id' => $subscription->id,
                'subscription_id' => null,
                'manages_cancel_at' => false,
            ]);
            $this->events->record('subscription_schedule.released', $schedule->refresh(), ['status' => SubscriptionSchedule::ACTIVE, 'subscription' => $subscription->id]);

            return $schedule;
        });
    }

    public function cancel(SubscriptionSchedule $schedule, bool $invoiceNow = true, bool $prorate = true): SubscriptionSchedule
    {
        return DB::transaction(function () use ($schedule, $invoiceNow, $prorate): SubscriptionSchedule {
            $schedule = SubscriptionSchedule::query()->lockForUpdate()->findOrFail($schedule->id);

            if (! $schedule->isUpdatable()) {
                throw new BillingException('Schedule :id is :status and cannot be canceled.', errorCode: 'schedule_not_cancelable', replace: ['id' => $schedule->id, 'status' => $schedule->status]);
            }

            $previous = ['status' => $schedule->status];
            $subscription = $schedule->subscription_id ? Subscription::query()->find($schedule->subscription_id) : null;

            $schedule->update(['status' => SubscriptionSchedule::CANCELED, 'canceled_at' => CarbonImmutable::now()]);

            if ($subscription && ! $subscription->status->isTerminal()) {
                $this->subscriptions->cancel($subscription, invoiceNow: $invoiceNow, prorate: $prorate);
            }

            $this->events->record('subscription_schedule.canceled', $schedule->refresh(), $previous);

            return $schedule;
        });
    }

    /**
     * Replaces the current and future phases (all of them while not_started); past phases stay.
     *
     * @param  list<array<string, mixed>>  $specs
     * @return array<string, mixed> schedule attributes to update
     */
    private function replacePhases(SubscriptionSchedule $schedule, array $specs): array
    {
        $now = CarbonImmutable::now();
        $active = $schedule->status === SubscriptionSchedule::ACTIVE;
        $attributes = [];

        if ($active) {
            $current = $schedule->currentPhase();
            $given = isset($specs[0]['start_date']) ? (int) $specs[0]['start_date'] : null;

            if ($given !== null && $given !== $current->start_date->getTimestamp()) {
                throw BillingException::invalid('The start_date of the current phase cannot change.', 'phases[0][start_date]');
            }

            [$start, $first] = [$current->start_date, $current->position];
        } else {
            $start = isset($specs[0]['start_date']) ? CarbonImmutable::createFromTimestampUTC((int) $specs[0]['start_date']) : $schedule->start_date;

            if ($start->lessThanOrEqualTo($now)) {
                throw BillingException::invalid('A schedule that has not started needs a start_date in the future; create it with start_date=now instead.', 'phases[0][start_date]');
            }

            $first = 0;
            $attributes['start_date'] = $start;
        }

        $customerCurrency = Customer::withTrashed()->whereKey($schedule->customer_id)->value('currency');
        $currency = $active ? $schedule->currency : null;
        $anchor = $active ? Subscription::query()->find($schedule->subscription_id)?->billing_cycle_anchor : null;
        $built = $this->phases->build($specs, $start, $first, $currency, $anchor, $customerCurrency);

        if ($customerCurrency && $customerCurrency !== $built['currency']) {
            throw BillingException::invalid('Customer is billed in :currency, not :requested.', 'phases', replace: ['currency' => $customerCurrency, 'requested' => $built['currency']]);
        }

        $attributes['currency'] = $built['currency'];

        $schedule->phases()->where('position', '>=', $first)->delete();

        foreach ($built['phases'] as $row) {
            $schedule->phases()->create($row);
        }

        return $attributes;
    }

    private function startDate(mixed $value, CarbonImmutable $now): CarbonImmutable
    {
        if ($value === null || $value === 'now') {
            return $now;
        }

        return CarbonImmutable::createFromTimestampUTC((int) $value);
    }

    private function assertCapacity(Customer $customer): void
    {
        $open = Subscription::query()->where('customer_id', $customer->id)
            ->whereNotIn('status', [SubscriptionStatus::Canceled->value, SubscriptionStatus::IncompleteExpired->value])->count()
            + SubscriptionSchedule::query()->where('customer_id', $customer->id)->where('status', SubscriptionSchedule::NOT_STARTED)->count();

        if ($open >= self::MAX_OPEN_PER_CUSTOMER) {
            throw BillingException::invalid('A customer can have at most 500 active subscriptions.', 'customer');
        }
    }

    /**
     * @param  array<string, mixed>|null  $given
     * @param  array<string, mixed>|null  $current
     * @return array<string, mixed>|null
     */
    private function defaults(?array $given, ?array $current = null): ?array
    {
        $merged = array_merge($current ?? [], array_filter($given ?? [], fn ($v) => $v !== null));

        if (isset($merged['collection_method']) && ! in_array($merged['collection_method'], ['charge_automatically', 'send_invoice'], true)) {
            throw BillingException::invalid('Invalid collection_method.', 'default_settings[collection_method]');
        }

        if (isset($merged['billing_cycle_anchor']) && ! in_array($merged['billing_cycle_anchor'], ['automatic', 'phase_start'], true)) {
            throw BillingException::invalid('Invalid billing_cycle_anchor.', 'default_settings[billing_cycle_anchor]');
        }

        return $merged ?: null;
    }

    /** @param  array<string, mixed>|null  $metadata */
    private function metadata(?array $metadata): ?array
    {
        return array_map('strval', array_filter($metadata ?? [], fn ($v) => $v !== null && $v !== '')) ?: null;
    }

    /**
     * @param  iterable<Discount>  $discounts
     * @return list<array<string, string>>
     */
    private function discountSpecs(iterable $discounts): array
    {
        $specs = [];

        foreach ($discounts as $discount) {
            $specs[] = $discount->promotion_code_id
                ? ['promotion_code' => $discount->promotion_code_id]
                : ['coupon' => $discount->coupon->public_id];
        }

        return $specs;
    }
}
