<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Subscription */
class SubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['items.price', 'discounts.coupon']);
        $this->items->each(fn ($item) => $item->setRelation('subscription', $this->resource));

        $discounts = $this->discounts->filter(fn ($d) => $d->subscription_item_id === null && ($d->end === null || $d->end->isFuture()))->values();
        $discount = $discounts->first();

        return [
            'id' => $this->id,
            'object' => 'subscription',
            'livemode' => (bool) $this->livemode,
            'customer' => Expand::value($request, 'customer', $this->customer_id, Expand::has($request, 'customer') ? $this->customer : null, CustomerResource::class),
            'status' => $this->status->value,
            'collection_method' => $this->collection_method->value,
            'days_until_due' => $this->days_until_due,
            'currency' => $this->currency,
            'description' => $this->description,
            'default_payment_method' => $this->default_payment_method,
            'default_tax_rates' => $this->default_tax_rates ?? [],
            'items' => [
                'object' => 'list',
                'data' => SubscriptionItemResource::collection($this->items)->resolve($request),
                'has_more' => false,
                'url' => '/v1/subscription_items?subscription='.$this->id,
            ],
            'start_date' => ($this->start_date ?? $this->created_at)?->getTimestamp(),
            'billing_cycle_anchor' => $this->billing_cycle_anchor->getTimestamp(),
            'billing_cycle_anchor_config' => $this->billing_cycle_anchor_config,
            'current_period_start' => $this->current_period_start->getTimestamp(),
            'current_period_end' => $this->current_period_end->getTimestamp(),
            'trial_start' => $this->trial_start?->getTimestamp(),
            'trial_end' => $this->trial_end?->getTimestamp(),
            'trial_settings' => $this->trial_settings ?? ['end_behavior' => ['missing_payment_method' => 'create_invoice', 'billing_cycle_anchor' => 'now']],
            'cancel_at' => $this->cancel_at?->getTimestamp(),
            'cancel_at_period_end' => $this->cancel_at_period_end,
            'canceled_at' => $this->canceled_at?->getTimestamp(),
            'ended_at' => $this->ended_at?->getTimestamp(),
            'cancellation_details' => $this->cancellation_details
                ?? ['reason' => null, 'comment' => null, 'feedback' => null],
            'pause_collection' => $this->pauseCollection(),
            'paused_at' => $this->paused_at?->getTimestamp(),
            'pause_resumes_at' => $this->pause_resumes_at?->getTimestamp(),
            'billing_thresholds' => $this->billing_thresholds ? [
                'amount_gte' => $this->billing_thresholds['amount_gte'],
                'reset_billing_cycle_anchor' => (bool) ($this->billing_thresholds['reset_billing_cycle_anchor'] ?? false),
            ] : null,
            'discount' => $discount ? DiscountResource::make($discount)->resolve($request) : null,
            'discounts' => Expand::has($request, 'discounts')
                ? DiscountResource::collection($discounts)->resolve($request)
                : $discounts->pluck('id')->all(),
            'latest_invoice' => Expand::value($request, 'latest_invoice', $this->latest_invoice_id, Expand::has($request, 'latest_invoice') ? $this->latestInvoice : null, InvoiceResource::class),
            'schedule' => $this->schedule_id,
            'dunning_policy' => $this->dunning_policy,
            'access_suspended_at' => $this->access_suspended_at?->getTimestamp(),
            'test_clock' => $this->customer?->test_clock_id,
            'billing_mode' => ['type' => 'classic'],
            'automatic_tax' => ['enabled' => (bool) $this->automatic_tax_enabled, 'disabled_reason' => null, 'liability' => null],
            'pending_update' => $this->pendingUpdateOutput(),
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
