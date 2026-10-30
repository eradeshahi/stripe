<?php

namespace App\Http\Resources;

use App\Models\InvoicePayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InvoicePayment */
class InvoicePaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'invoice_payment',
            'livemode' => (bool) $this->livemode,
            'invoice' => $this->invoice_id,
            'amount_paid' => $this->amount,
            'currency' => $this->currency,
            'status' => 'paid',
            'payment' => [
                'type' => $this->out_of_band ? 'out_of_band' : 'payment',
                'reference' => $this->reference,
                'payment' => $this->payment_id,
            ],
            'status_transitions' => ['paid_at' => $this->paid_at?->getTimestamp()],
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
