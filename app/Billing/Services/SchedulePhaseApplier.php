<?php

namespace App\Billing\Services;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\SubscriptionStatus;
use App\Http\Rules\Metadata;
use App\Models\Customer;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use App\Models\SubscriptionSchedulePhase;
use Carbon\CarbonImmutable;

/**
 * Pushes a phase's configuration onto the subscription it manages, always through SubscriptionService so
 * proration and events behave exactly like a direct subscription update.
 */
class SchedulePhaseApplier
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly EventRecorder $events,
    ) {}

    /**
     * Phase values after inheriting the schedule's default_settings.
     *
     * @param  array<string, mixed>|null  $defaults
     * @return array<string, mixed>
     */
    public function effective(SubscriptionSchedulePhase $phase, ?array $defaults): array
    {
        $defaults ??= [];

        return [
            'collection_method' => $phase->collection_method ?? $defaults['collection_method'] ?? null,
            'days_until_due' => $phase->days_until_due ?? $defaults['invoice_settings']['days_until_due'] ?? null,
            'default_payment_method' => $phase->default_payment_method ?? $defaults['default_payment_method'] ?? null,
            'default_tax_rates' => $phase->default_tax_rates ?? [],
            'description' => $phase->description ?? $defaults['description'] ?? null,
            'billing_cycle_anchor' => $phase->billing_cycle_anchor ?? $defaults['billing_cycle_anchor'] ?? 'automatic',
        ];
    }

    /** The subscription of the schedule's first phase. Payment behavior is allow_incomplete: a schedule cannot carry it. */
    public function createSubscription(SubscriptionSchedule $schedule, SubscriptionSchedulePhase $phase): Subscription
    {
        $now = CarbonImmutable::now();
        $effective = $this->effective($phase, $schedule->default_settings);
        $sendInvoice = $effective['collection_method'] === CollectionMethod::SendInvoice->value;
        $trialing = $phase->trial_end?->greaterThan($now) ?? false;

        $options = array_filter([
            'currency' => $schedule->currency,
            'collection_method' => $effective['collection_method'],
            'days_until_due' => $sendInvoice ? $effective['days_until_due'] : null,
            'payment_behavior' => 'allow_incomplete',
            'trial_end' => $trialing ? $phase->trial_end->getTimestamp() : null,
            'backdate_start_date' => ! $trialing && $phase->start_date->lessThan($now) ? $phase->start_date->getTimestamp() : null,
            'discounts' => $phase->discounts,
            'metadata' => Metadata::normalize($phase->metadata),
            'default_payment_method' => $effective['default_payment_method'],
            'default_tax_rates' => $effective['default_tax_rates'],
            'description' => $effective['description'],
            'add_invoice_items' => $phase->add_invoice_items,
            'schedule_id' => $schedule->id,
        ], fn ($value) => $value !== null && $value !== []);

        $items = array_map(fn (array $item) => array_filter($item, fn ($v) => $v !== null && $v !== []), $phase->items);
        $customer = Customer::query()->findOrFail($schedule->customer_id);

        return $this->subscriptions->create($customer, $items, $options);
    }

    /**
     * Applies what differs between $old and $new to the live subscription. $at is the instant the change is
     * attributed to (the phase boundary) for proration; null means now.
     *
     * @param  array<string, mixed>|null  $oldDefaults
     * @param  array<string, mixed>|null  $newDefaults
     */
    public function change(
        Subscription $subscription,
        SubscriptionSchedulePhase $old,
        ?array $oldDefaults,
        SubscriptionSchedulePhase $new,
        ?array $newDefaults,
        string $proration,
        ?CarbonImmutable $at = null,
        bool $entering = false,
    ): bool {
        $subscription->unsetRelation('items')->load('items.price');
        $before = $this->effective($old, $oldDefaults);
        $after = $this->effective($new, $newDefaults);
        $now = CarbonImmutable::now();
        $params = [];

        if ($old->items != $new->items) {
            $params['items'] = $this->itemChanges($subscription, $old, $new);
        }

        foreach (['default_payment_method', 'description', 'default_tax_rates'] as $key) {
            if ($before[$key] != $after[$key]) {
                $params[$key] = $after[$key] ?: null;
            }
        }

        if (($before['collection_method'] !== $after['collection_method'] || $before['days_until_due'] !== $after['days_until_due']) && $after['collection_method']) {
            $params['collection_method'] = $after['collection_method'];

            if ($after['collection_method'] === CollectionMethod::SendInvoice->value && $after['days_until_due']) {
                $params['days_until_due'] = $after['days_until_due'];
            }
        }

        if ($old->discounts != $new->discounts) {
            $params['discounts'] = $new->discounts ?: null;
        }

        if ($new->metadata && $new->metadata != $old->metadata) {
            $params['metadata'] = $new->metadata;
        }

        $params += $this->trialChange($subscription, $old, $new, $now);

        if ($entering && $after['billing_cycle_anchor'] === 'phase_start' && ! isset($params['trial_end'])
            && $subscription->status !== SubscriptionStatus::Trialing) {
            $params['billing_cycle_anchor'] = 'now';
        }

        if ($entering) {
            $this->addPendingItems($subscription, $new);
        }

        if ($params === []) {
            return false;
        }

        $params['proration_behavior'] = $proration;

        if ($at) {
            $params['proration_date'] = max($subscription->current_period_start, min($at, $subscription->current_period_end))->getTimestamp();
        }

        $this->subscriptions->update($subscription, $params);

        return true;
    }

    /**
     * cancel_at follows an end_behavior=cancel schedule while it runs its last phase, and is only ever
     * cleared again if the schedule set it.
     */
    public function syncCancelDate(SubscriptionSchedule $schedule, Subscription $subscription): void
    {
        $last = $schedule->phases->last();
        $wanted = $schedule->end_behavior === 'cancel' && $schedule->status === SubscriptionSchedule::ACTIVE
            && $schedule->current_phase_position === $last->position;

        if ($wanted && ! $subscription->cancel_at?->equalTo($last->end_date)) {
            $this->setCancelAt($subscription, $last->end_date, $subscription->canceled_at ?? CarbonImmutable::now());
            $schedule->update(['manages_cancel_at' => true]);
        } elseif (! $wanted && $schedule->manages_cancel_at) {
            $this->setCancelAt($subscription, null, null);
            $schedule->update(['manages_cancel_at' => false]);
        }
    }

    public function detach(Subscription $subscription, bool $keepCancelDate = true): void
    {
        $previous = ['schedule' => $subscription->schedule_id];
        $attributes = ['schedule_id' => null];

        if (! $keepCancelDate && $subscription->cancel_at) {
            $previous += ['cancel_at' => $subscription->cancel_at->getTimestamp(), 'canceled_at' => $subscription->canceled_at?->getTimestamp()];
            $attributes += ['cancel_at' => null, 'canceled_at' => null];
        }

        $subscription->update($attributes);
        $this->events->record('customer.subscription.updated', $subscription, $previous);
    }

    private function setCancelAt(Subscription $subscription, ?CarbonImmutable $at, ?CarbonImmutable $canceledAt): void
    {
        $previous = ['cancel_at' => $subscription->cancel_at?->getTimestamp(), 'canceled_at' => $subscription->canceled_at?->getTimestamp()];

        $subscription->update(['cancel_at' => $at, 'canceled_at' => $canceledAt, 'cancel_at_period_end' => false]);
        $this->events->record('customer.subscription.updated', $subscription, $previous);
    }

    /**
     * Items are matched by price: same price keeps its si_ id, missing ones are removed, new ones added.
     *
     * @return list<array<string, mixed>>
     */
    private function itemChanges(Subscription $subscription, SubscriptionSchedulePhase $old, SubscriptionSchedulePhase $new): array
    {
        $live = $subscription->items->keyBy('price_id');
        $oldItems = collect($old->items)->keyBy('price');
        $entries = [];

        foreach ($new->items as $item) {
            $entry = ['tax_rates' => $item['tax_rates']];

            if ($item['quantity'] !== null) {
                $entry['quantity'] = $item['quantity'];
            }

            if ($item['metadata']) {
                $entry['metadata'] = $item['metadata'];
            }

            if ($existing = $live->get($item['price'])) {
                $entry['id'] = $existing->id;

                if (($oldItems->get($item['price'])['discounts'] ?? []) != $item['discounts']) {
                    $entry['discounts'] = $item['discounts'];
                }
            } else {
                $entry['price'] = $item['price'];

                if ($item['discounts']) {
                    $entry['discounts'] = $item['discounts'];
                }
            }

            $entries[] = $entry;
        }

        $kept = collect($new->items)->pluck('price');

        foreach ($live as $priceId => $existing) {
            if (! $kept->contains($priceId)) {
                $entries[] = ['id' => $existing->id, 'deleted' => true];
            }
        }

        return $entries;
    }

    /** @return array<string, int|string> */
    private function trialChange(Subscription $subscription, SubscriptionSchedulePhase $old, SubscriptionSchedulePhase $new, CarbonImmutable $now): array
    {
        $open = in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true);

        if ($new->trial_end?->greaterThan($now) && $open && ! ($subscription->trial_end && $new->trial_end->equalTo($subscription->trial_end))) {
            return ['trial_end' => $new->trial_end->getTimestamp()];
        }

        $trialIsOurs = $old->trial_end !== null && $new->trial_end === null;

        if ($trialIsOurs && $subscription->status === SubscriptionStatus::Trialing && $subscription->trial_end?->greaterThan($now)) {
            return ['trial_end' => 'now'];
        }

        return [];
    }

    private function addPendingItems(Subscription $subscription, SubscriptionSchedulePhase $phase): void
    {
        foreach ($phase->add_invoice_items ?? [] as $entry) {
            $price = Price::query()->with('product')->findOrFail($entry['price']);
            $amount = $price->amountForQuantity($entry['quantity'], $subscription->currency);

            $item = InvoiceItem::create([
                'customer_id' => $subscription->customer_id,
                'subscription_id' => $subscription->id,
                'price_id' => $price->id,
                'description' => "{$entry['quantity']} × {$price->product->name}",
                'quantity' => 1,
                'unit_amount' => $amount,
                'amount' => $amount,
                'currency' => $subscription->currency,
            ]);
            $this->events->record('invoiceitem.created', $item->refresh());
        }
    }
}
