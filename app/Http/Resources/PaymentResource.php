<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Payment */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'payment',
            'invoice' => $this->invoice_id,
            'customer' => $this->customer_id,
            'provider' => $this->provider,
            'provider_reference' => $this->provider_reference,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'redirect_url' => $this->redirect_url,
            'failure_code' => $this->failure_code,
            'failure_message' => $this->failure_message,
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
