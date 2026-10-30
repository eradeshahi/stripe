<?php

namespace App\Providers;

use App\Billing\Services\CheckoutService;
use App\Models\Invoice;
use Illuminate\Support\ServiceProvider;

class CheckoutServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Completed checkout sessions follow their first invoice: paid -> async_payment_succeeded.
        Invoice::updated(fn (Invoice $invoice) => app(CheckoutService::class)->invoiceUpdated($invoice));
    }
}
