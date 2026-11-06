<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\BillingPortalSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BillingPortalSession */
class BillingPortalSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'billing_portal.session',
            'configuration' => Expand::value($request, 'configuration', $this->configuration_id, Expand::has($request, 'configuration') ? $this->configuration : null, BillingPortalConfigurationResource::class),
            'created' => $this->created_at?->getTimestamp(),
            'customer' => $this->customer_id,
            'flow' => $this->flow,
            'livemode' => (bool) $this->livemode,
            'locale' => $this->locale,
            'on_behalf_of' => null,
            'return_url' => $this->return_url,
            'url' => $this->url,
        ];
    }
}
