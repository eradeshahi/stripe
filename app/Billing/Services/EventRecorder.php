<?php

namespace App\Billing\Services;

use App\Billing\Jobs\DeliverWebhook;
use App\Models\Event;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;

/**
 * Persists domain events (the /v1/events feed) and fans them out to webhook endpoints.
 */
class EventRecorder
{
    /**
     * @param  array<string, mixed>  $previousAttributes
     */
    public function record(string $type, Model $object, array $previousAttributes = []): Event
    {
        $event = Event::create([
            'type' => $type,
            'object_id' => $object->getKey(),
            'data' => $object->toResource()->resolve(),
            'previous_attributes' => $previousAttributes ?: null,
            'account_id' => $object->getAttribute('account_id'),
            'livemode' => $object->getAttribute('livemode'),
        ]);

        // Unscoped on purpose: the explicit account + mode match is the isolation guarantee for delivery.
        WebhookEndpoint::withoutGlobalScopes()
            ->where('account_id', $event->account_id)
            ->where('livemode', $event->livemode)
            ->where('status', 'enabled')
            ->get()
            ->filter(fn (WebhookEndpoint $endpoint) => $endpoint->listensTo($type))
            ->each(function (WebhookEndpoint $endpoint) use ($event): void {
                $delivery = WebhookDelivery::create([
                    'webhook_endpoint_id' => $endpoint->id,
                    'event_id' => $event->id,
                    'account_id' => $event->account_id,
                    'livemode' => $event->livemode,
                ]);

                DeliverWebhook::dispatch($delivery->id)->afterCommit();
            });

        return $event;
    }
}
