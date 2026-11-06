<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Feature */
class FeatureResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'entitlements.feature',
            'active' => (bool) $this->active,
            'livemode' => (bool) $this->livemode,
            'lookup_key' => $this->lookup_key,
            'metadata' => (object) ($this->metadata ?? []),
            'name' => $this->name,
        ];
    }
}
