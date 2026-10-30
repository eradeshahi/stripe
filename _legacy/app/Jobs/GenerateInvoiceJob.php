<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Subscription;
use App\Services\Billing\InvoiceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class GenerateInvoiceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(private readonly string $subscriptionId)
    {
    }

    public function handle(InvoiceService $invoiceService): void
    {
        $subscription = Subscription::query()->find($this->subscriptionId);

        if (! $subscription) {
            throw new ModelNotFoundException('Subscription not found for invoice generation');
        }

        $invoiceService->generateForSubscription($subscription);
    }
}

