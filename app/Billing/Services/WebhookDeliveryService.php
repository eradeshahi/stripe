<?php

namespace App\Billing\Services;

use App\Models\Event;
use App\Models\WebhookDelivery;

/**
 * Terminal delivery transitions. Query-builder updates on purpose: the delivery job runs without a tenant
 * context and must still be able to settle rows (the job asserts tenancy itself before any network I/O).
 */
class WebhookDeliveryService
{
    public function fail(WebhookDelivery $delivery, string $error, ?string $message = null): void
    {
        $changed = WebhookDelivery::withoutGlobalScopes()
            ->whereKey($delivery->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'failed',
                'error' => $error,
                'last_error' => $message ?? $error,
                'abandoned_at' => now(),
                'next_attempt_at' => null,
            ]);

        if ($changed) {
            $this->release($delivery->event_id);
        }
    }

    public function succeed(WebhookDelivery $delivery, array $attributes): void
    {
        $changed = WebhookDelivery::withoutGlobalScopes()
            ->whereKey($delivery->id)
            ->where('status', 'pending')
            ->update($attributes + ['status' => 'succeeded', 'succeeded_at' => now(), 'next_attempt_at' => null, 'error' => null, 'last_error' => null]);

        if ($changed) {
            $this->release($delivery->event_id);
        }
    }

    public function abandonPending(string $endpointId, string $error): void
    {
        WebhookDelivery::withoutGlobalScopes()
            ->where('webhook_endpoint_id', $endpointId)
            ->where('status', 'pending')
            ->get()
            ->each(fn (WebhookDelivery $delivery) => $this->fail($delivery, $error));
    }

    private function release(string $eventId): void
    {
        Event::withoutGlobalScopes()->whereKey($eventId)->where('pending_webhooks', '>', 0)->decrement('pending_webhooks');
    }
}
