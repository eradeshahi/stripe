<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\Price;
use App\Models\SubscriptionSchedule;
use App\Models\SubscriptionSchedulePhase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SubscriptionSchedule */
class SubscriptionScheduleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing('phases');

        $current = $this->currentPhase();
        $currency = $this->phases->isNotEmpty() ? Price::query()->find($this->phases->first()->items[0]['price'])?->currency : null;

        return [
            'id' => $this->id,
            'object' => 'subscription_schedule',
            'livemode' => (bool) $this->livemode,
            'customer' => Expand::value($request, 'customer', $this->customer_id, Expand::has($request, 'customer') ? $this->customer : null, CustomerResource::class),
            'subscription' => Expand::value($request, 'subscription', $this->subscription_id, Expand::has($request, 'subscription') ? $this->subscription : null, SubscriptionResource::class),
            'status' => $this->status,
            'end_behavior' => $this->end_behavior,
            'current_phase' => $current ? ['start_date' => $current->start_date->getTimestamp(), 'end_date' => $current->end_date->getTimestamp()] : null,
            'phases' => $this->phases->map(fn (SubscriptionSchedulePhase $phase) => $this->phase($phase, $currency))->all(),
            'default_settings' => $this->defaultSettings(),
            'released_subscription' => $this->released_subscription_id,
            'created' => $this->created_at?->getTimestamp(),
            'canceled_at' => $this->canceled_at?->getTimestamp(),
            'completed_at' => $this->completed_at?->getTimestamp(),
            'released_at' => $this->released_at?->getTimestamp(),
            'metadata' => (object) ($this->metadata ?? []),
            'test_clock' => $this->customer?->test_clock_id,
        ];
    }

    /** @return array<string, mixed> */
    private function phase(SubscriptionSchedulePhase $phase, ?string $currency): array
    {
        return [
            'start_date' => $phase->start_date->getTimestamp(),
            'end_date' => $phase->end_date->getTimestamp(),
            'currency' => $currency,
            'items' => array_map(fn (array $item) => [
                'price' => $item['price'],
                'quantity' => $item['quantity'],
                'metadata' => (object) $item['metadata'],
                'tax_rates' => $item['tax_rates'],
                'discounts' => $item['discounts'],
            ], $phase->items),
            'add_invoice_items' => $phase->add_invoice_items ?? [],
            'billing_cycle_anchor' => $phase->billing_cycle_anchor,
            'collection_method' => $phase->collection_method,
            'default_payment_method' => $phase->default_payment_method,
            'default_tax_rates' => $phase->default_tax_rates ?? [],
            'description' => $phase->description,
            'discounts' => $phase->discounts ?? [],
            'invoice_settings' => ['days_until_due' => $phase->days_until_due],
            'metadata' => (object) ($phase->metadata ?? []),
            'proration_behavior' => $phase->proration_behavior,
            'trial_end' => $phase->trial_end?->getTimestamp(),
            'iterations' => $phase->iterations,
            'duration' => $phase->duration,
        ];
    }

    /** @return array<string, mixed> */
    private function defaultSettings(): array
    {
        $settings = $this->default_settings ?? [];

        return [
            'billing_cycle_anchor' => $settings['billing_cycle_anchor'] ?? 'automatic',
            'collection_method' => $settings['collection_method'] ?? null,
            'default_payment_method' => $settings['default_payment_method'] ?? null,
            'description' => $settings['description'] ?? null,
            'invoice_settings' => ['days_until_due' => $settings['invoice_settings']['days_until_due'] ?? null],
        ];
    }
}
