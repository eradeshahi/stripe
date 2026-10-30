<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\WebhookRequest;
use App\Support\Enums\WebhookStatus;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class RetryPaymentWebhooksCommand extends Command
{
    protected $signature = 'billing:retry-payment-webhooks {--limit=50}';

    protected $description = 'Dispatch retry jobs for failed payment webhooks.';

    public function handle(): int
    {
        $limit = (int) $this->option('limit');

        WebhookRequest::query()
            ->where('status', WebhookStatus::Failed->value)
            ->whereColumn('attempt', '<', 'max_attempts')
            ->where(function ($query): void {
                $query->whereNull('next_retry_at')
                    ->orWhere('next_retry_at', '<=', CarbonImmutable::now());
            })
            ->limit($limit)
            ->each(function (WebhookRequest $webhook): void {
                \App\Jobs\RetryPaymentWebhook::dispatch($webhook->id);
            });

        $this->info('Retry jobs dispatched.');

        return self::SUCCESS;
    }
}

