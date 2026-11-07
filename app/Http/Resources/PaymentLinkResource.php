<?php

namespace App\Http\Resources;

use App\Billing\Support\CheckoutCollection;
use App\Billing\Support\CustomText;
use App\Billing\Support\Expand;
use App\Models\PaymentLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PaymentLink */
class PaymentLinkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $after = $this->after_completion;
        $subscription = $this->subscription_data ?? [];
        $items = ($this->relationLoaded('items') ? $this->items : $this->items()->get())->loadMissing('price.product');

        return [
            'id' => $this->id,
            'object' => 'payment_link',
            'active' => $this->active,
            'after_completion' => [
                'type' => $after['type'],
                'hosted_confirmation' => $after['type'] === 'hosted_confirmation' ? ['custom_message' => $after['hosted_confirmation']['custom_message'] ?? null] : null,
                'redirect' => $after['type'] === 'redirect' ? ['url' => $after['redirect']['url']] : null,
            ],
            'allow_promotion_codes' => $this->allow_promotion_codes,
            'automatic_tax' => ['enabled' => (bool) $this->automatic_tax_enabled, 'liability' => null],
            'billing_address_collection' => $this->billing_address_collection,
            'consent_collection' => CheckoutCollection::consentResource($this->consent_terms_of_service),
            'currency' => $this->currency ?? $items->first()?->price?->currency,
            'custom_text' => CustomText::resource($this->custom_text),
            'customer_creation' => $this->customer_creation,
            'inactive_message' => $this->inactive_message,
            'livemode' => (bool) $this->livemode,
            'metadata' => (object) ($this->metadata ?? []),
            'payment_method_collection' => $this->payment_method_collection,
            'phone_number_collection' => ['enabled' => (bool) $this->phone_number_collection],
            'restrictions' => $this->completed_sessions_limit === null ? null : ['completed_sessions' => [
                'count' => (int) $this->completed_sessions_count,
                'limit' => $this->completed_sessions_limit,
            ]],
            'shipping_address_collection' => CheckoutCollection::shippingResource($this->shipping_allowed_countries),
            'subscription_data' => [
                'description' => $subscription['description'] ?? null,
                'metadata' => (object) ($subscription['metadata'] ?? []),
                'trial_period_days' => $subscription['trial_period_days'] ?? null,
                'trial_settings' => $subscription['trial_settings'] ?? null,
            ],
            'url' => $this->url(),
            ...(Expand::has($request, 'line_items') ? ['line_items' => [
                'object' => 'list',
                'data' => PaymentLinkItemResource::collection($items)->resolve($request),
                'has_more' => false,
                'url' => "/v1/payment_links/{$this->id}/line_items",
            ]] : []),
        ];
    }
}
