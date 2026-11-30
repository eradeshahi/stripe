<?php

namespace App\Console\Commands;

use App\Billing\Services\UsageReconciler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:usage:reconcile')]
#[Description('Recount finalized metered lines whose usage changed afterwards (late or cancelled meter events) and record or invoice the difference')]
class ReconcileUsage extends Command
{
    public function handle(UsageReconciler $reconciler): int
    {
        $stats = $reconciler->run();

        $this->info("Checked {$stats['checked']} line(s): {$stats['corrected']} corrected, {$stats['errors']} error(s).");

        return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
