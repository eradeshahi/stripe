<?php

namespace App\Http\Resources;

use App\Models\WebhookEndpoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WebhookEndpoint */
class WebhookEndpointResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'webhook_endpoint',
            'api_version' => $this->api_version,
            'created' => $this->created_at?->getTimestamp(),
            'description' => $this->description,
            'disabled_reason' => $this->disabled_reason,
            'enabled_events' => $this->enabled_events,
            'livemode' => (bool) $this->livemode,
            'metadata' => (object) ($this->metadata ?? []),
            'previous_secret_expires_at' => $this->previousSecretActive() ? $this->previous_secret_expires_at->getTimestamp() : null,
            // Only on create, rotate_secret and a URL change; never retrievable afterwards.
            'secret' => $this->when($this->revealSecret, fn () => $this->secret),
            'status' => $this->status,
            'url' => $this->url,
        ];
    }
}
