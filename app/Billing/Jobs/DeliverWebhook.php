<?php

namespace App\Billing\Jobs;

use App\Billing\Services\WebhookDeliveryService;
use App\Billing\Services\WebhookEndpointService;
use App\Billing\Services\WebhookSigner;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Billing\Support\SafeWebhookTransport;
use App\Billing\Support\TransportResult;
use App\Models\Account;
use App\Models\Event;
use App\Models\WebhookDelivery;
use App\Models\WebhookDeliveryAttempt;
use App\Models\WebhookEndpoint;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes one delivery attempt for one event x endpoint. Retries are scheduled in the database
 * (next_attempt_at, picked up by billing:webhooks:dispatch-due), not by the queue.
 * Receivers verify "Billing-Signature"; see docs/webhooks.md.
 */
class DeliverWebhook implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    /** A claimed attempt that never reports back is retried after this long. */
    private const LEASE_SECONDS = 120;

    public function __construct(public readonly string $deliveryId)
    {
        $this->onQueue(config('billing.webhooks.queue'));
    }

    public function uniqueId(): string
    {
        return $this->deliveryId;
    }

    public function handle(
        SafeWebhookTransport $transport,
        WebhookSigner $signer,
        WebhookDeliveryService $deliveries,
        WebhookEndpointService $endpoints,
        BillingContext $context,
        Clock $clock,
    ): void {
        // A sync queue runs this inside a test clock advance; delivery bookkeeping must stay on real time.
        if ($clock->pinned()) {
            $clock->at($clock->wall(), fn () => $this->deliver($transport, $signer, $deliveries, $endpoints, $context));

            return;
        }

        $this->deliver($transport, $signer, $deliveries, $endpoints, $context);
    }

    private function deliver(
        SafeWebhookTransport $transport,
        WebhookSigner $signer,
        WebhookDeliveryService $deliveries,
        WebhookEndpointService $endpoints,
        BillingContext $context,
    ): void {
        $delivery = $this->claim($deliveries);

        if (! $delivery) {
            return;
        }

        $event = Event::withoutGlobalScopes()->find($delivery->event_id);
        $endpoint = WebhookEndpoint::withoutGlobalScopes()->find($delivery->webhook_endpoint_id);

        if (! $event || ! $endpoint) {
            $deliveries->fail($delivery, 'endpoint_disabled', 'The endpoint or event no longer exists.');

            return;
        }

        $account = Account::find($endpoint->account_id);

        if (! $account || ! $this->sameTenant($delivery, $event, $endpoint)) {
            Log::error('Webhook delivery refused: tenant mismatch.', [
                'delivery' => $delivery->id, 'event' => $event->id, 'endpoint' => $endpoint->id,
            ]);
            $deliveries->fail($delivery, 'tenant_mismatch', 'Event and endpoint do not belong to the same account and mode.');

            return;
        }

        $context->runAs($account, (bool) $endpoint->livemode, function () use ($delivery, $event, $endpoint, $transport, $signer, $deliveries, $endpoints): void {
            $this->attempt($delivery, $event, $endpoint, $transport, $signer, $deliveries, $endpoints);
        });
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Webhook delivery job crashed.', ['delivery' => $this->deliveryId, 'error' => $exception->getMessage()]);
    }

    private function claim(WebhookDeliveryService $deliveries): ?WebhookDelivery
    {
        return DB::transaction(function () use ($deliveries): ?WebhookDelivery {
            $delivery = WebhookDelivery::withoutGlobalScopes()->lockForUpdate()->find($this->deliveryId);

            if (! $delivery || $delivery->status !== 'pending' || $delivery->next_attempt_at?->gt(now())) {
                return null;
            }

            if ($delivery->created_at->lt(now()->subHours((int) config('billing.webhooks.retry_window_hours') + 1))) {
                $deliveries->fail($delivery, 'abandoned', 'The retry window has closed.');

                return null;
            }

            WebhookDelivery::withoutGlobalScopes()->whereKey($delivery->id)
                ->update(['next_attempt_at' => now()->addSeconds(self::LEASE_SECONDS)]);

            return $delivery;
        });
    }

    private function sameTenant(WebhookDelivery $delivery, Event $event, WebhookEndpoint $endpoint): bool
    {
        return $delivery->event_id === $event->id
            && $delivery->webhook_endpoint_id === $endpoint->id
            && $event->account_id === $endpoint->account_id
            && $delivery->account_id === $endpoint->account_id
            && (bool) $event->livemode === (bool) $endpoint->livemode
            && (bool) $delivery->livemode === (bool) $endpoint->livemode;
    }

    private function attempt(
        WebhookDelivery $delivery,
        Event $event,
        WebhookEndpoint $endpoint,
        SafeWebhookTransport $transport,
        WebhookSigner $signer,
        WebhookDeliveryService $deliveries,
        WebhookEndpointService $endpoints,
    ): void {
        if (! $endpoint->isEnabled()) {
            $deliveries->fail($delivery, 'endpoint_disabled');

            return;
        }

        if ($endpoint->previous_secret !== null && ! $endpoint->previousSecretActive()) {
            $endpoint->update(['previous_secret' => null, 'previous_secret_expires_at' => null]);
        }

        $body = json_encode($event->payload(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $number = $delivery->attempts + 1;
        $timestamp = now()->getTimestamp();

        $result = $transport->send($endpoint->url, $body, [
            'Billing-Signature' => $signer->header($endpoint, $body, $timestamp),
            'Billing-Event-Id' => $event->id,
            'Billing-Delivery-Attempt' => (string) $number,
            'User-Agent' => 'Billing-Webhooks/1.0',
            'Accept' => '*/*',
        ], (bool) $endpoint->livemode);

        WebhookDeliveryAttempt::create([
            'webhook_delivery_id' => $delivery->id,
            'attempt_number' => $number,
            'signature_t' => $timestamp,
            'request_url' => $result->url,
            'resolved_ip' => $result->resolvedIp,
            'http_status' => $result->status,
            'error' => $result->error,
            'response_body' => $result->body !== '' ? $result->body : null,
            'duration_ms' => $result->durationMs,
        ]);

        $record = [
            'attempts' => $number,
            'last_attempt_at' => now(),
            'response_status' => $result->status,
            'response_body' => $result->body !== '' ? $result->body : null,
        ];

        if ($result->succeeded()) {
            $deliveries->succeed($delivery, $record);
            $endpoint->update(['last_success_at' => now(), 'first_failure_at' => null, 'failure_notified_at' => null]);

            return;
        }

        $this->failAttempt($delivery, $endpoint, $result, $number, $record, $deliveries, $endpoints);
    }

    /** @param  array<string, mixed>  $record */
    private function failAttempt(
        WebhookDelivery $delivery,
        WebhookEndpoint $endpoint,
        TransportResult $result,
        int $number,
        array $record,
        WebhookDeliveryService $deliveries,
        WebhookEndpointService $endpoints,
    ): void {
        if ($endpoint->first_failure_at === null) {
            $endpoint->update(['first_failure_at' => now()]);
        }

        $message = $result->message ?? ($result->status !== null ? "Endpoint responded with HTTP {$result->status}." : $result->error);
        $livemode = (bool) $endpoint->livemode;
        $next = $this->nextAttemptAt($delivery, $number, $livemode);

        WebhookDelivery::withoutGlobalScopes()->whereKey($delivery->id)->update($record);

        if ($next === null) {
            $deliveries->fail($delivery, $result->error, $message);
        } else {
            WebhookDelivery::withoutGlobalScopes()->whereKey($delivery->id)
                ->update(['next_attempt_at' => $next, 'error' => $result->error, 'last_error' => $message]);
        }

        $window = (int) config('billing.webhooks.retry_window_hours') * 3600;
        $threshold = $next === null && $livemode ? $window - (int) last(config('billing.webhooks.live_backoff_seconds')) : $window;

        if ($endpoint->isEnabled() && $endpoint->first_failure_at->diffInSeconds(now(), absolute: true) >= $threshold) {
            $endpoints->disableFailing($endpoint->refresh());
        } else {
            $endpoints->warnIfFailing($endpoint);
        }
    }

    private function nextAttemptAt(WebhookDelivery $delivery, int $attempt, bool $livemode): ?CarbonInterface
    {
        $delays = config('billing.webhooks.'.($livemode ? 'live' : 'test').'_backoff_seconds');

        if (! $livemode && $attempt > count($delays)) {
            return null;
        }

        $delay = $delays[min($attempt - 1, count($delays) - 1)];

        if ($attempt > 1) {
            $delay = (int) round($delay * random_int(90, 110) / 100);
        }

        $next = now()->addSeconds($delay);

        if ($livemode && $next->gt($delivery->created_at->copy()->addHours((int) config('billing.webhooks.retry_window_hours')))) {
            return null;
        }

        return $next;
    }
}
