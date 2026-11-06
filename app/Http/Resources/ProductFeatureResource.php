<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ProductFeature */
class ProductFeatureResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'product_feature',
            'entitlement_feature' => (new FeatureResource($this->feature))->resolve($request),
            'livemode' => (bool) $this->livemode,
        ];
    }
}
