<?php

namespace App\Http\Resources;

use App\Models\BillingPortalConfiguration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BillingPortalConfiguration */
class BillingPortalConfigurationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'billing_portal.configuration',
            'active' => $this->active,
            'application' => null,
            'business_profile' => (object) ($this->business_profile ?? []),
            'created' => $this->created_at?->getTimestamp(),
            'default_return_url' => $this->default_return_url,
            'features' => $this->features,
            'is_default' => $this->isDefault(),
            'livemode' => (bool) $this->livemode,
            'login_page' => ['enabled' => false, 'url' => null],
            'metadata' => (object) ($this->metadata ?? []),
            'name' => $this->name,
            'updated' => $this->updated_at?->getTimestamp(),
        ];
    }
}
