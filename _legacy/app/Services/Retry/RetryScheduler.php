<?php

declare(strict_types=1);

namespace App\Services\Retry;

use App\Models\WebhookRequest;
use Illuminate\Support\Carbon;

final class RetryScheduler
{
    public function scheduleNextAttempt(WebhookRequest $webhook, int $intervalDays): void
    {
        $webhook->update([
            'status' => 'failed',
            'next_retry_at' => Carbon::now()->addDays($intervalDays),
        ]);
    }
}

