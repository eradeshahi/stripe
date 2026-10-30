use App\Support\Enums\WebhookStatus;
<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Invoice;
use App\Models\WebhookRequest;
use App\Repositories\Contracts\WebhookRepositoryInterface;
use Illuminate\Support\Carbon;

final class WebhookRepository implements WebhookRepositoryInterface
{
    /**
     * @param array<string, mixed> $attributes
     */
    public function createForInvoice(Invoice $invoice, array $attributes): WebhookRequest
    {
        return $invoice->webhookRequests()->create($attributes);
    }

    public function markAsAcknowledged(WebhookRequest $webhook): WebhookRequest
    {
        $webhook->update([
            'status' => WebhookStatus::Acknowledged,
        ]);

        return $webhook->refresh();
    }

    public function findPending(string $webhookId): ?WebhookRequest
    {
        return WebhookRequest::query()
            ->where('id', $webhookId)
            ->whereIn('status', [WebhookStatus::Pending->value, WebhookStatus::Failed->value])
            ->where(function ($query): void {
                $query->whereNull('next_retry_at')
                    ->orWhere('next_retry_at', '<=', Carbon::now());
            })
            ->first();
    }

    public function recordResponse(WebhookRequest $webhook, array $response): WebhookRequest
    {
        $webhook->update([
            'status' => $response['status'] ?? $webhook->status,
            'response_status_code' => $response['status_code'] ?? null,
            'response_body' => $response['body'] ?? null,
            'attempt' => $webhook->attempt + 1,
            'next_retry_at' => $response['next_retry_at'] ?? null,
            'last_error' => $response['error'] ?? null,
        ]);

        if ($webhook->hasReachedMaxAttempts() && $webhook->status !== WebhookStatus::Acknowledged) {
            $webhook->update([
                'status' => WebhookStatus::Failed,
                'next_retry_at' => null,
            ]);
        }

        return $webhook->refresh();
    }
}

