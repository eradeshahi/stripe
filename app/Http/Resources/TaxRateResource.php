<?php

namespace App\Http\Resources;

use App\Models\TaxRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxRate */
class TaxRateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'tax_rate',
            'active' => (bool) ($this->active ?? true),
            'country' => $this->country,
            'created' => $this->created_at?->getTimestamp(),
            'description' => $this->description,
            'display_name' => $this->display_name,
            'inclusive' => (bool) $this->inclusive,
            'jurisdiction' => $this->jurisdiction,
            'livemode' => (bool) $this->livemode,
            'metadata' => (object) ($this->metadata ?? []),
            'percentage' => (float) $this->percentage,
            'state' => $this->state,
            'tax_type' => $this->tax_type,
        ];
    }
}
