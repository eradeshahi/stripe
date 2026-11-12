<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use App\Billing\Support\UnsafeWebhookDestination;
use App\Billing\Support\WebhookUrlGuard;
use App\Models\Account;
use App\Models\Event;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\WebhookEndpointAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Endpoint lifecycle. Everything here runs inside an active billing context (API request or job). */
class WebhookEndpointService
{
    public function __construct(
        private readonly WebhookUrlGuard $guard,
        private readonly WebhookDeliveryService $deliveries,
        private readonly EventRecorder $events,
        private readonly BillingContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  array<string, mixed>  $data  url, enabled_events, description?, metadata?, api_version? */
    public function create(array $data): WebhookEndpoint
    {
        if (WebhookEndpoint::query()->count() >= (int) config('billing.webhooks.max_endpoints')) {
            throw new BillingException(
                'You have reached the maximum number of webhook endpoints for this mode.',
                errorCode: 'webhook_endpoint_limit',
            );
        }

        $endpoint = WebhookEndpoint::create([
            'url' => $this->validUrl($data['url']),
            'enabled_events' => array_values(array_unique($data['enabled_events'])),
            'description' => $data['description'] ?? null,
            'metadata' => $data['metadata'] ?? [],
            'api_version' => $data['api_version'] ?? null,
            'secret' => WebhookSigner::generateSecret(),
            'status' => 'enabled',
        ]);

        $endpoint->revealSecret = true;
        $this->audit->recordApi('webhook_endpoint.created', $endpoint, null, ['url' => $endpoint->url, 'enabled_events' => $endpoint->enabled_events]);

        return $endpoint;
    }

    /** @param  array<string, mixed>  $data */
    public function update(WebhookEndpoint $endpoint, array $data): WebhookEndpoint
    {
        $changes = array_intersect_key($data, array_flip(['enabled_events', 'description', 'metadata']));

        if (isset($changes['enabled_events'])) {
            $changes['enabled_events'] = array_values(array_unique($changes['enabled_events']));
        }

        $rotated = false;

        $url = isset($data['url']) ? $this->validUrl($data['url']) : null;

        if ($url !== null && $url !== $endpoint->url) {
            $changes += ['url' => $url, 'secret' => WebhookSigner::generateSecret(), 'previous_secret' => null, 'previous_secret_expires_at' => null];
            $rotated = true;
        }

        if (array_key_exists('disabled', $data) && $data['disabled'] !== null) {
            if ($data['disabled']) {
                $changes += ['status' => 'disabled', 'disabled_reason' => 'manual', 'disabled_at' => now()];
            } else {
                $this->validUrl($changes['url'] ?? $endpoint->url);
                $changes += ['status' => 'enabled', 'disabled_reason' => null, 'disabled_at' => null, 'first_failure_at' => null, 'failure_notified_at' => null];
            }
        }

        $before = $endpoint->only(['url', 'status']);
        $endpoint->update($changes);
        $endpoint->revealSecret = $rotated;
        $this->audit->recordApi('webhook_endpoint.updated', $endpoint, $before, $endpoint->only(['url', 'status']) + ['secret_rotated' => $rotated]);

        return $endpoint;
    }

    public function rotateSecret(WebhookEndpoint $endpoint, int $expireCurrentInHours): WebhookEndpoint
    {
        $keepOld = $expireCurrentInHours > 0;

        // Locked and re-read, so a concurrent rotation's secret becomes previous_secret instead of being lost.
        return DB::transaction(function () use ($endpoint, $keepOld, $expireCurrentInHours): WebhookEndpoint {
            $endpoint = WebhookEndpoint::query()->lockForUpdate()->findOrFail($endpoint->id);

            $endpoint->update([
                'previous_secret' => $keepOld ? $endpoint->secret : null,
                'previous_secret_expires_at' => $keepOld ? now()->addHours($expireCurrentInHours) : null,
                'secret' => WebhookSigner::generateSecret(),
            ]);
            $endpoint->revealSecret = true;
            $this->audit->recordApi('webhook_endpoint.secret_rotated', $endpoint);

            return $endpoint;
        });
    }

    /** Disables for good reason (continuous failure) and tells the account's other endpoints and its developers. */
    public function disableFailing(WebhookEndpoint $endpoint): void
    {
        DB::transaction(function () use ($endpoint): void {
            $endpoint->update(['status' => 'disabled', 'disabled_reason' => 'failing', 'disabled_at' => now()]);
            $this->deliveries->abandonPending($endpoint->id, 'endpoint_disabled');
            $this->events->record('webhook_endpoint.disabled', $endpoint);
            $this->alert($endpoint, WebhookEndpointAlert::DISABLED);
        });
    }

    /** Once per failing streak, after billing.webhooks.failing_notice_after_hours. */
    public function warnIfFailing(WebhookEndpoint $endpoint): void
    {
        $after = (int) config('billing.webhooks.failing_notice_after_hours');

        if ($after < 1 || ! $endpoint->isEnabled() || $endpoint->first_failure_at === null || $endpoint->first_failure_at->gt(now()->subHours($after))) {
            return;
        }

        // Claimed with a conditional update: concurrent failing attempts must not warn twice.
        $claimed = WebhookEndpoint::withoutGlobalScopes()->whereKey($endpoint->id)->whereNull('failure_notified_at')
            ->update(['failure_notified_at' => now()]);

        $claimed && $this->alert($endpoint, WebhookEndpointAlert::FAILING);
    }

    private function alert(WebhookEndpoint $endpoint, string $type): void
    {
        $account = Account::query()->find($endpoint->account_id);

        $account && Notification::send(WebhookEndpointAlert::recipients($account), new WebhookEndpointAlert($account, $endpoint, $type));
    }

    public function delete(WebhookEndpoint $endpoint): void
    {
        DB::transaction(function () use ($endpoint): void {
            $this->deliveries->abandonPending($endpoint->id, 'endpoint_disabled');
            $endpoint->delete();
            $this->audit->recordApi('webhook_endpoint.deleted', $endpoint, ['url' => $endpoint->url]);
        });
    }

    public function resend(Event $event, WebhookEndpoint $endpoint): WebhookDelivery
    {
        if ($event->account_id !== $endpoint->account_id || $event->livemode !== $endpoint->livemode) {
            throw BillingException::noSuch("No such webhook_endpoint: ':id'", 'webhook_endpoint', replace: ['id' => $endpoint->id]);
        }

        if ($event->created_at->lt(now()->subDays((int) config('billing.webhooks.event_retention_days')))) {
            throw BillingException::invalid('Events older than 30 days can no longer be resent.', 'event');
        }

        if (! $endpoint->isEnabled()) {
            throw BillingException::invalid('This webhook endpoint is disabled.', 'webhook_endpoint');
        }

        return DB::transaction(function () use ($event, $endpoint): WebhookDelivery {
            Event::query()->whereKey($event->id)->increment('pending_webhooks');

            return $this->events->schedule($event, $endpoint, 'manual');
        })->refresh();
    }

    private function validUrl(string $url): string
    {
        try {
            return $this->guard->validate($url, $this->context->livemode());
        } catch (UnsafeWebhookDestination $e) {
            throw BillingException::invalid($e->getMessage(), 'url');
        }
    }
}
