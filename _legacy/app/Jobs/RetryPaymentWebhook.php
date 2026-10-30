<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Repositories\Contracts\WebhookRepositoryInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class RetryPaymentWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(private readonly string $webhookId)
    {
    }

    public function handle(WebhookRepositoryInterface $webhooks): void
    {
        $pending = $webhooks->findPending($this->webhookId);

        if ($pending) {
            SendPaymentWebhook::dispatch($pending->id);
        }
    }
}

