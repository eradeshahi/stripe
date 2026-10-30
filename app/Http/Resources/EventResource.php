<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Event */
class EventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'event',
            'type' => $this->type,
            'data' => array_filter([
                'object' => $this->data,
                'previous_attributes' => $this->previous_attributes,
            ]),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
