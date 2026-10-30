<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Invoice;
use App\Models\WebhookRequest;

interface WebhookRepositoryInterface
{
    /**
     * @param array<string, mixed> $attributes
     */
    public function createForInvoice(Invoice $invoice, array $attributes): WebhookRequest;

    public function markAsAcknowledged(WebhookRequest $webhook): WebhookRequest;

    public function findPending(string $webhookId): ?WebhookRequest;

    public function recordResponse(WebhookRequest $webhook, array $response): WebhookRequest;
}

