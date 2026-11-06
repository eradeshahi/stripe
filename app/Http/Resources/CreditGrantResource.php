<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\CreditGrant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CreditGrant */
class CreditGrantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'billing.credit_grant',
            'livemode' => (bool) $this->livemode,
            'amount' => CreditBalanceTransactionResource::monetary($this->amount, $this->currency),
            'applicability_config' => ['scope' => ['price_type' => $this->scope]],
            'category' => $this->category,
            'customer' => Expand::value($request, 'customer', $this->customer_id, $this->relationLoaded('customer') ? $this->customer : null, CustomerResource::class),
            'effective_at' => $this->effective_at->getTimestamp(),
            'expires_at' => $this->expires_at?->getTimestamp(),
            'metadata' => (object) ($this->metadata ?? []),
            'name' => $this->name,
            'priority' => $this->priority,
            'test_clock' => $this->customer?->test_clock_id,
            'voided_at' => $this->voided_at?->getTimestamp(),
            'created' => $this->created_at?->getTimestamp(),
            'updated' => $this->updated_at?->getTimestamp(),
        ];
    }
}
