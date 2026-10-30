<?php

namespace App\Http\Resources;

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
            'currency' => $this->currency,
            'balance' => $this->balance,
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
