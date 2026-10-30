<?php

namespace App\Http\Resources;

use App\Models\CustomerTaxId;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CustomerTaxId */
class TaxIdResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'tax_id',
            'country' => $this->country,
            'created' => $this->created_at?->getTimestamp(),
            'customer' => $this->customer_id,
            'livemode' => $this->livemode,
            'type' => $this->type,
            'value' => $this->value,
            'verification' => ['status' => 'unavailable', 'verified_address' => null, 'verified_name' => null],
        ];
    }
}
