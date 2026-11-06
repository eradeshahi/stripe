<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\CustomerBalanceTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CustomerBalanceTransaction */
class CustomerBalanceTransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'customer_balance_transaction',
            'livemode' => $this->livemode,
            'type' => $this->type,
            'amount' => $this->amount,
            'ending_balance' => $this->ending_balance,
            'currency' => $this->currency,
            'description' => $this->description,
            'customer' => Expand::value($request, 'customer', $this->customer_id, $this->relationLoaded('customer') ? $this->customer : null, CustomerResource::class),
            'invoice' => Expand::value($request, 'invoice', $this->invoice_id, $this->relationLoaded('invoice') ? $this->invoice : null, InvoiceResource::class),
            'credit_note' => $this->credit_note_id,
            'metadata' => $this->metadata === null ? null : (object) $this->metadata,
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
