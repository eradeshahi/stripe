<?php

namespace App\Http\Resources;

use App\Models\CreditNoteLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CreditNoteLine */
class CreditNoteLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'credit_note_line_item',
            'livemode' => (bool) $this->livemode,
            'type' => $this->type,
            'invoice_line_item' => $this->invoice_line_item_id,
            'description' => $this->description,
            'quantity' => $this->quantity,
            'unit_amount' => $this->unit_amount,
            'amount' => $this->amount,
            'discount_amount' => $this->discount_amount,
            'pretax_credit_amounts' => $this->pretax_credit_amounts ?? [],
            'tax_rates' => $this->tax_rate_ids ?? [],
            'taxes' => array_map(fn (array $tax) => [
                'amount' => $tax['amount'],
                'tax_behavior' => $tax['inclusive'] ? 'inclusive' : 'exclusive',
                'tax_rate_details' => ['tax_rate' => $tax['tax_rate']],
            ], $this->taxes ?? []),
        ];
    }
}
