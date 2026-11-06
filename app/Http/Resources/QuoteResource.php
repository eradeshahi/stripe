<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\Quote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Quote */
class QuoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $computed = $this->computed ?? [];
        $upfront = $computed['upfront'] ?? null;
        $linked = in_array($this->status, ['open', 'accepted'], true);

        return [
            'id' => $this->id,
            'object' => 'quote',
            'livemode' => (bool) $this->livemode,
            'status' => $this->status,
            'number' => $this->number,
            'customer' => Expand::value($request, 'customer', $this->customer_id, Expand::has($request, 'customer') ? $this->customer : null, CustomerResource::class),
            'subscription' => Expand::value($request, 'subscription', $this->subscription_id, Expand::has($request, 'subscription') ? $this->subscription : null, SubscriptionResource::class),
            'invoice' => Expand::value($request, 'invoice', $this->invoice_id, Expand::has($request, 'invoice') ? $this->invoice : null, InvoiceResource::class),
            'from_quote' => $this->from_quote_id ? ['is_revision' => (bool) $this->from_quote_is_revision, 'quote' => $this->from_quote_id] : null,
            'collection_method' => $this->collection_method,
            'currency' => $this->currency,
            'days_until_due' => $this->days_until_due,
            'invoice_settings' => ['days_until_due' => $this->days_until_due],
            'header' => $this->header,
            'description' => $this->description,
            'footer' => $this->footer,
            'discounts' => $this->discounts ?? [],
            'amount_subtotal' => $this->amount_subtotal,
            'amount_total' => $this->amount_total,
            'total_details' => ['amount_discount' => $this->amount_discount, 'amount_shipping' => 0, 'amount_tax' => $this->amount_tax],
            'computed' => [
                'recurring' => $computed['recurring'] ?? null,
                'upfront' => $upfront ? array_diff_key($upfront, ['lines' => 1]) : null,
            ],
            'subscription_data' => (object) ($this->subscription_data ?? []),
            'status_transitions' => [
                'finalized_at' => $this->finalized_at?->getTimestamp(),
                'accepted_at' => $this->accepted_at?->getTimestamp(),
                'canceled_at' => $this->canceled_at?->getTimestamp(),
            ],
            'automatic_tax' => ['enabled' => (bool) $this->automatic_tax_enabled, 'status' => $this->automatic_tax_status, 'liability' => null],
            'expires_at' => $this->expires_at->getTimestamp(),
            'hosted_quote_url' => $linked ? $this->hostedUrl() : null,
            'pdf_url' => $linked ? $this->pdfUrl() : null,
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
            ...(Expand::has($request, 'line_items') ? ['line_items' => [
                'object' => 'list',
                'data' => QuoteLineItemResource::collection($this->lineItems)->resolve($request),
                'has_more' => false,
                'url' => "/v1/quotes/{$this->id}/line_items",
            ]] : []),
        ];
    }
}
