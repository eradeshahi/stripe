<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\WebhookRequest;
use App\Repositories\Contracts\WebhookRepositoryInterface;
use App\Support\Enums\WebhookStatus;
use App\Services\Integrations\PaymentWebhookClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SendPaymentWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(private readonly string $webhookId)
    {
    }

    public function handle(
        WebhookRepositoryInterface $webhooks,
        PaymentWebhookClient $client,
    ): void {
        $webhook = $webhooks->findPending($this->webhookId);

        if (! $webhook || $webhook->hasReachedMaxAttempts()) {
            return;
        }

        try {
            $response = $client->send($webhook->payload);

            if ($response->successful()) {
                $webhooks->recordResponse($webhook, [
                    'status' => WebhookStatus::Acknowledged,
                    'status_code' => $response->status(),
                    'body' => $response->json(),
                ]);
            } else {
                $this->handleFailure($webhooks, $webhook, $response->body());
            }
        } catch (Throwable $exception) {
            $this->handleFailure($webhooks, $webhook, $exception->getMessage());
            Log::error('Payment webhook send failed', [
                'webhook_id' => $webhook->id,
                'error' => $exception->getMessage(),
            ]);
            throw $exception;
        }
    }

    private function handleFailure(
        WebhookRepositoryInterface $webhooks,
        WebhookRequest $webhook,
        ?string $error = null
    ): void {
        $nextRetry = now()->addDay();

        $webhooks->recordResponse($webhook, [
            'status' => WebhookStatus::Failed,
            'status_code' => null,
            'body' => null,
            'next_retry_at' => $nextRetry,
            'error' => $error,
        ]);
    }
}

