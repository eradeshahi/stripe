<?php

namespace App\Console\Commands;

use App\Billing\Services\PaymentReconciler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:payments:reconcile')]
#[Description('Ask payment gateways about connection payments still open on our side; cancel the abandoned ones')]
class ReconcilePayments extends Command
{
    public function handle(PaymentReconciler $reconciler): int
    {
        $stats = $reconciler->run();

        $this->info("Checked {$stats['checked']} payment(s): {$stats['settled']} settled, {$stats['abandoned']} abandoned, {$stats['errors']} error(s).");

        return self::SUCCESS;
    }
}
