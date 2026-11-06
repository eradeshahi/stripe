<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\CreditNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CreditNote */
class CreditNoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing('lines');

        return [
            'id' => $this->id,
            'object' => 'credit_note',
            'livemode' => (bool) $this->livemode,
            'number' => $this->number,
            'invoice' => Expand::value($request, 'invoice', $this->invoice_id, $this->relationLoaded('invoice') ? $this->invoice : null, InvoiceResource::class),
            'customer' => Expand::value($request, 'customer', $this->customer_id, $this->relationLoaded('customer') ? $this->customer : null, CustomerResource::class),
            'customer_balance_transaction' => $this->customer_balance_transaction_id,
            'status' => $this->status,
            'type' => $this->type,
            'reason' => $this->reason,
            'memo' => $this->memo,
            'currency' => $this->currency,
            'subtotal' => $this->subtotal,
            'discount_amount' => $this->discount_amount,
            'discount_amounts' => $this->discount_amounts ?? [],
            'pretax_credit_amounts' => $this->pretax_credit_amounts ?? [],
            'total_taxes' => array_map(fn (array $tax) => [
                'amount' => $tax['amount'],
                'tax_behavior' => $tax['inclusive'] ? 'inclusive' : 'exclusive',
                'tax_rate_details' => ['tax_rate' => $tax['tax_rate']],
            ], $this->total_taxes ?? []),
            'total' => $this->total,
            'amount' => $this->total,
            'pre_payment_amount' => $this->pre_payment_amount,
            'post_payment_amount' => $this->post_payment_amount,
            'credit_amount' => $this->credit_amount,
            'out_of_band_amount' => $this->out_of_band_amount,
            'refunds' => $this->refunds ?? [],
            'lines' => [
                'object' => 'list',
                'data' => CreditNoteLineResource::collection($this->lines)->resolve($request),
                'has_more' => false,
                'url' => $this->exists ? "/v1/credit_notes/{$this->id}/lines" : '/v1/credit_notes/preview/lines',
            ],
            'effective_at' => $this->effective_at?->getTimestamp(),
            'voided_at' => $this->voided_at?->getTimestamp(),
            'pdf' => $this->pdfUrl(),
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
