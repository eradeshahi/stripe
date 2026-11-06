<?php

namespace App\Http\Resources;

use App\Models\ProductFeature;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ProductFeature */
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
