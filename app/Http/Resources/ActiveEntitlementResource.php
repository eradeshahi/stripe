<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\ActiveEntitlement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ActiveEntitlement */
class ActiveEntitlementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'entitlements.active_entitlement',
            'feature' => Expand::value($request, 'feature', $this->feature_id, $this->feature, FeatureResource::class),
            'livemode' => (bool) $this->livemode,
            'lookup_key' => $this->feature->lookup_key,
        ];
    }
}
