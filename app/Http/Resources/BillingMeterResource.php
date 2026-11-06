<?php

namespace App\Http\Resources;

use App\Models\BillingMeter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BillingMeter */
class BillingMeterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'billing.meter',
            'created' => $this->created_at?->getTimestamp(),
            'updated' => $this->updated_at?->getTimestamp(),
            'display_name' => $this->display_name,
            'event_name' => $this->event_name,
            'default_aggregation' => ['formula' => $this->aggregation],
            'customer_mapping' => ['type' => 'by_id', 'event_payload_key' => $this->customer_key],
            'value_settings' => ['event_payload_key' => $this->value_key],
            'event_time_window' => $this->event_time_window,
            'status' => $this->status,
            'status_transitions' => ['deactivated_at' => $this->deactivated_at?->getTimestamp()],
            'livemode' => $this->livemode,
        ];
    }
}
