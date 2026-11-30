<?php

namespace App\Http\Resources;

use App\Models\DunningPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DunningPolicy */
class DunningPolicyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'billing.dunning_policy',
            'access_cutoff_days' => $this->access_cutoff_days,
            'created' => $this->created_at?->getTimestamp(),
            'dunning_max_days' => $this->dunning_max_days,
            'dunning_retry_days' => $this->dunning_retry_days,
            'final_action' => $this->final_action,
            'livemode' => (bool) $this->livemode,
            'mark_uncollectible' => (bool) $this->mark_uncollectible,
            'metadata' => (object) ($this->metadata ?? []),
            'name' => $this->name,
            'payment_request_interval_hours' => $this->payment_request_interval_hours,
            'renewal_grace_hours' => $this->renewal_grace_hours,
        ];
    }
}
