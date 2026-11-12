<?php

namespace App\Http\Resources;

use App\Billing\Support\CheckoutCollection;
use App\Billing\Support\CustomText;
use App\Billing\Support\Expand;
use App\Models\CheckoutSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CheckoutSession */
class CheckoutSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $line = Expand::has($request, 'line_items');

        return [
            'id' => $this->id,
            'object' => 'checkout.session',
            'livemode' => (bool) $this->livemode,
            'mode' => $this->mode,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'ui_mode' => $this->ui_mode,
            'url' => $this->url(),
            'success_url' => $this->success_url,
            'cancel_url' => $this->cancel_url,
            'client_reference_id' => $this->client_reference,
            'custom_text' => CustomText::resource($this->custom_text),
            'phone_number_collection' => ['enabled' => (bool) $this->phone_number_collection],
            'shipping_address_collection' => CheckoutCollection::shippingResource($this->shipping_allowed_countries),
            'consent_collection' => CheckoutCollection::consentResource($this->consent_terms_of_service),
            'customer' => Expand::value($request, 'customer', $this->customer_id, Expand::has($request, 'customer') ? $this->customer : null, CustomerResource::class),
            'customer_email' => $this->customer_email,
            'customer_details' => $this->customer_details,
            'shipping_details' => $this->shipping_details,
            'collected_information' => $this->shipping_details ? ['shipping_details' => $this->shipping_details] : null,
            'consent' => $this->consent,
            'subscription' => Expand::value($request, 'subscription', $this->subscription_id, Expand::has($request, 'subscription') ? $this->subscription : null, SubscriptionResource::class),
            'invoice' => Expand::value($request, 'invoice', $this->invoice_id, Expand::has($request, 'invoice') ? $this->invoice : null, InvoiceResource::class),
            'currency' => $this->currency,
            'amount_subtotal' => $this->amount_subtotal,
            'amount_total' => $this->amount_total,
            'total_details' => [
                'amount_discount' => $this->amount_discount,
                'amount_shipping' => 0,
                'amount_tax' => $this->amount_tax,
            ],
            'discounts' => $this->discounts ?? [],
            'allow_promotion_codes' => $this->allow_promotion_codes,
            'payment_link' => $this->payment_link_id,
            'payment_gateway' => $this->payment_gateway_id,
            'payment_method' => Expand::value($request, 'payment_method', $this->payment_method_id, $this->payment_method_id && Expand::has($request, 'payment_method') ? $this->paymentMethod : null, PaymentMethodResource::class),
            'payment_method_collection' => $this->payment_method_collection,
            'billing_address_collection' => $this->billing_address_collection,
            'automatic_tax' => ['enabled' => (bool) $this->automatic_tax_enabled, 'status' => $this->automatic_tax_status, 'liability' => null],
            'locale' => $this->locale,
            'expires_at' => $this->expires_at->getTimestamp(),
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
            ...($line ? ['line_items' => [
                'object' => 'list',
                'data' => CheckoutSessionItemResource::collection($this->items)->resolve($request),
                'has_more' => false,
                'url' => "/v1/checkout/sessions/{$this->id}/line_items",
            ]] : []),
        ];
    }
}
