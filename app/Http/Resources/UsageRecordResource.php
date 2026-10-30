<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\UsageRecord */
class UsageRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'usage_record',
            'livemode' => $this->livemode,
            'subscription_item' => $this->subscription_item_id,
            'quantity' => $this->quantity,
            'action' => $this->action,
            'timestamp' => $this->timestamp->getTimestamp(),
        ];
    }
}
