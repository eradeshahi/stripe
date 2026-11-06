<?php

namespace App\Console\Commands;

use App\Billing\Services\MetricsSnapshots;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:metrics:refresh')]
#[Description('Recompute the cached dashboard metrics of every account, mode and currency')]
class RefreshMetricsSnapshots extends Command
{
    public function handle(MetricsSnapshots $snapshots): int
    {
        $this->info('Refreshed '.$snapshots->refreshAll().' metric snapshots.');

        return self::SUCCESS;
    }
}
