<?php

namespace App\Billing\Jobs;

use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\WebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * POSTs one event to one endpoint. Receivers verify the "Billing-Signature" header:
 *   t=<unix time>,v1=<hex hmac_sha256("<t>.<raw body>", endpoint secret)>
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $deliveryId) {}

    public function tries(): int
    {
        return (int) config('billing.webhooks.max_attempts');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 1800, 3600, 7200, 21600, 43200];
    }

    public function handle(): void
    {
        $delivery = WebhookDelivery::withoutGlobalScopes()->findOrFail($this->deliveryId);
        $account = Account::findOrFail($delivery->account_id);

        app(BillingContext::class)->runAs($account, (bool) $delivery->livemode, fn () => $this->send($delivery->load(['endpoint', 'event'])));
    }

    private function send(WebhookDelivery $delivery): void
    {
        $event = $delivery->event;

        $body = json_encode([
            'id' => $event->id,
            'object' => 'event',
            'type' => $event->type,
            'created' => $event->created_at->getTimestamp(),
            'data' => array_filter([
                'object' => $event->data,
                'previous_attributes' => $event->previous_attributes,
            ]),
        ], JSON_THROW_ON_ERROR);

        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", $delivery->endpoint->secret);

        $response = Http::timeout(10)
            ->withHeaders(['Billing-Signature' => "t={$timestamp},v1={$signature}"])
            ->withBody($body, 'application/json')
            ->post($delivery->endpoint->url);

        $delivery->update([
            'attempts' => $delivery->attempts + 1,
            'status' => $response->successful() ? 'succeeded' : 'pending',
            'response_status' => $response->status(),
            'response_body' => mb_substr($response->body(), 0, 2000),
        ]);

        if (! $response->successful()) {
            throw new RuntimeException("Webhook endpoint responded with HTTP {$response->status()}.");
        }
    }

    public function failed(Throwable $exception): void
    {
        WebhookDelivery::withoutGlobalScopes()->whereKey($this->deliveryId)->update([
            'status' => 'failed',
            'last_error' => mb_substr($exception->getMessage(), 0, 2000),
        ]);
    }
}
