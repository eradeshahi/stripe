<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\WebhookEndpoint */
class WebhookEndpointResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'webhook_endpoint',
            'url' => $this->url,
            'enabled_events' => $this->enabled_events,
            'status' => $this->status,
            // Only returned once, right after creation.
            'secret' => $this->when($this->wasRecentlyCreated, $this->secret),
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
