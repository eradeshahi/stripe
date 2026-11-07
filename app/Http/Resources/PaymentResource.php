<?php

namespace App\Http\Resources;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Support\Expand;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Payment */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'payment',
            'livemode' => $this->livemode,
            'invoice' => Expand::value($request, 'invoice', $this->invoice_id, Expand::has($request, 'invoice') ? $this->invoice : null, InvoiceResource::class),
            'customer' => Expand::value($request, 'customer', $this->customer_id, Expand::has($request, 'customer') ? $this->customer : null, CustomerResource::class),
            'payment_method' => $this->payment_method_id,
            'provider' => $this->provider,
            'payment_gateway' => $this->payment_gateway_id,
            'provider_reference' => $this->provider_reference,
            'provider_details' => (object) ($this->provider_details ?? []),
            'amount' => $this->amount,
            'amount_received' => $this->status === PaymentStatus::Succeeded ? $this->amount : 0,
            'refunded_amount' => $this->refunded_amount,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'redirect_url' => $this->redirect_url,
            'failure_code' => $this->failure_code,
            'failure_message' => $this->failure_message,
            'requires_refund_at' => $this->requires_refund_at?->getTimestamp(),
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
