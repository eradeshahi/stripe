<?php

namespace App\Http\Resources;

use App\Models\TaxRegistration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxRegistration */
class TaxRegistrationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'tax.registration',
            'active_from' => $this->active_from->getTimestamp(),
            'country' => $this->country,
            'country_options' => [strtolower($this->country) => ['state' => $this->state]],
            'created' => $this->created_at?->getTimestamp(),
            'expires_at' => $this->expires_at?->getTimestamp(),
            'livemode' => (bool) $this->livemode,
            'status' => $this->status(),
        ];
    }
}
