<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\Price;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Price */
class PriceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $tiered = $this->billing_scheme === 'tiered';

        return [
            'id' => $this->id,
            'object' => 'price',
            'active' => (bool) ($this->active ?? true),
            'billing_scheme' => $this->billing_scheme ?? 'per_unit',
            'created' => $this->created_at?->getTimestamp(),
            'currency' => $this->currency,
            'livemode' => (bool) $this->livemode,
            'lookup_key' => $this->lookup_key,
            'metadata' => (object) ($this->metadata ?? []),
            'nickname' => $this->nickname,
            'product' => Expand::value(
                $request, 'product', $this->product_id,
                Expand::has($request, 'product') ? $this->product : null, ProductResource::class,
            ),
            'recurring' => $this->isRecurring() ? [
                'aggregate_usage' => $this->isMetered() && $this->meter_id === null ? ($this->aggregate_usage ?? 'sum') : null,
                'interval' => $this->recurring_interval->value,
                'interval_count' => $this->recurring_interval_count,
                'meter' => $this->meter_id,
                'trial_period_days' => null,
                'usage_type' => $this->usage_type->value,
            ] : null,
            'tax_behavior' => $this->tax_behavior ?? 'unspecified',
            'tiers_mode' => $this->tiers_mode,
            'transform_quantity' => $this->transform_quantity,
            'type' => $this->type,
            'unit_amount' => $this->unit_amount,
            'unit_amount_decimal' => $tiered ? null : ($this->unit_amount_decimal ?? ($this->unit_amount === null ? null : (string) $this->unit_amount)),
            ...(Expand::has($request, 'tiers') ? ['tiers' => $this->tiers] : []),
            ...(Expand::has($request, 'currency_options') ? ['currency_options' => $this->currencyOptionsOutput()] : []),
        ];
    }

    /** @return object|array<string, array<string, mixed>> */
    private function currencyOptionsOutput(): object|array
    {
        $tiered = $this->billing_scheme === 'tiered';
        $options = [];

        foreach ($this->currency_options ?? [] as $currency => $option) {
            $options[$currency] = [
                'custom_unit_amount' => null,
                'tax_behavior' => $option['tax_behavior'] ?? 'unspecified',
                'unit_amount' => $tiered ? null : ($option['unit_amount'] ?? null),
                'unit_amount_decimal' => $tiered ? null : ($option['unit_amount_decimal'] ?? null),
                ...($tiered ? ['tiers' => $option['tiers'] ?? []] : []),
            ];
        }

        return $options === [] ? (object) [] : $options;
    }
}
