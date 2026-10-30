<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\WebhookDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WebhookDelivery */
class WebhookDeliveryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'webhook_delivery',
            'created' => $this->created_at?->getTimestamp(),
            'event' => $this->event_id,
            'webhook_endpoint' => $this->webhook_endpoint_id,
            'livemode' => (bool) $this->livemode,
            'status' => $this->status,
            'trigger' => $this->trigger,
            'attempt_count' => (int) $this->attempts,
            'error' => $this->error,
            'response_status' => $this->response_status,
            'next_attempt_at' => $this->next_attempt_at?->getTimestamp(),
            'last_attempt_at' => $this->last_attempt_at?->getTimestamp(),
            'succeeded_at' => $this->succeeded_at?->getTimestamp(),
            'abandoned_at' => $this->abandoned_at?->getTimestamp(),
            'attempts' => $this->when(Expand::has($request, 'attempts'), fn () => $this->deliveryAttempts->map(fn ($attempt) => [
                'id' => $attempt->id,
                'object' => 'webhook_delivery_attempt',
                'attempt_number' => $attempt->attempt_number,
                'created' => $attempt->created_at?->getTimestamp(),
                'request_url' => $attempt->request_url,
                'resolved_ip' => $attempt->resolved_ip,
                'http_status' => $attempt->http_status,
                'error' => $attempt->error,
                'response_body' => $attempt->response_body,
                'duration_ms' => $attempt->duration_ms,
            ])->all()),
        ];
    }
}
