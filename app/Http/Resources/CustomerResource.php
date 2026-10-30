<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Customer */
class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'customer',
            'livemode' => $this->livemode,
            'external_id' => $this->external_id,
            'email' => $this->email,
            'name' => $this->name,
            'phone' => $this->phone,
            'description' => $this->description,
            'individual_name' => $this->individual_name,
            'business_name' => $this->business_name,
            'address' => $this->address,
            'shipping' => $this->shipping,
            'preferred_locales' => $this->preferred_locales ?? [],
            'currency' => $this->currency,
            'balance' => $this->balance,
            'delinquent' => $this->delinquent,
            'tax_exempt' => $this->tax_exempt,
            'invoice_prefix' => $this->invoice_prefix,
            'next_invoice_sequence' => $this->next_invoice_sequence,
            'invoice_settings' => $this->invoiceSettings(),
            'test_clock' => Expand::value($request, 'test_clock', $this->test_clock_id, $this->testClock, TestClockResource::class),
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
