<?php

namespace App\Filament\Resources\WebhookEndpoints;

use App\Billing\Services\AuditLogger;
use App\Billing\Services\EventRecorder;
use App\Billing\Services\WebhookEndpointService;
use App\Billing\Support\BillingContext;
use App\Models\Event;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Security\PasswordConfirmation;
use Illuminate\Support\Facades\Gate;

/** Dashboard entry point for webhook mutations: authorizes, delegates to the services, audits what they do not. */
class WebhookEndpointManager
{
    public function __construct(
        private WebhookEndpointService $endpoints,
        private EventRecorder $events,
        private AuditLogger $audit,
        private BillingContext $context,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data): WebhookEndpoint
    {
        $this->authorize(sensitive: true);

        return $this->endpoints->create($data);
    }

    /** @param  array<string, mixed>  $data  a changed url comes back with a fresh secret */
    public function update(WebhookEndpoint $endpoint, array $data): WebhookEndpoint
    {
        $this->authorize(sensitive: true);

        return $this->endpoints->update($endpoint, $data);
    }

    public function setDisabled(WebhookEndpoint $endpoint, bool $disabled): void
    {
        $this->authorize();
        $this->endpoints->update($endpoint, ['disabled' => $disabled]);
    }

    public function rotate(WebhookEndpoint $endpoint, int $expireOldInHours): WebhookEndpoint
    {
        $this->authorize(sensitive: true);

        $rotated = $this->endpoints->rotateSecret($endpoint, $expireOldInHours);
        $this->audit->record('webhook_endpoint.secret_rotated', $endpoint, after: [
            'old_secret_expires_at' => $rotated->previous_secret_expires_at?->toIso8601String(),
        ]);

        return $rotated;
    }

    public function delete(WebhookEndpoint $endpoint): void
    {
        $this->authorize();
        $this->endpoints->delete($endpoint);
    }

    public function revealSecret(WebhookEndpoint $endpoint): string
    {
        $this->authorize(sensitive: true);
        $this->audit->record('webhook_endpoint.secret_revealed', $endpoint);

        return $endpoint->secret;
    }

    public function sendTest(WebhookEndpoint $endpoint): Event
    {
        $this->authorize();

        $event = $this->events->recordTest($endpoint);
        $this->audit->record('webhook_endpoint.test_sent', $endpoint, after: ['event' => $event->id]);

        return $event;
    }

    public function resend(Event $event, WebhookEndpoint $endpoint): WebhookDelivery
    {
        $this->authorize();

        $delivery = $this->endpoints->resend($event, $endpoint);
        $this->audit->record('event.resent', $event, after: ['webhook_endpoint' => $endpoint->id, 'delivery' => $delivery->id]);

        return $delivery;
    }

    /** Sensitive operations (where events go, the signing secret) also need a recent password confirmation. */
    private function authorize(bool $sensitive = false): void
    {
        Gate::authorize('developers.write');
        abort_unless($this->context->active(), 403);

        if ($sensitive) {
            app(PasswordConfirmation::class)->ensureRecent();
        }
    }
}
