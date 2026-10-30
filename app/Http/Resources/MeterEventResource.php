<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\MeterEvent */
class MeterEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'object' => 'billing.meter_event',
            'created' => $this->created_at?->getTimestamp(),
            'event_name' => $this->event_name,
            'identifier' => $this->identifier,
            'livemode' => $this->livemode,
            'payload' => (object) $this->payload,
            'timestamp' => $this->timestamp->getTimestamp(),
        ];
    }
}
