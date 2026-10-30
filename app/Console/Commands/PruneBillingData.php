<?php

namespace App\Console\Commands;

use App\Http\Middleware\Idempotency;
use App\Models\IdempotencyKey;
use App\Models\RequestLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:prune')]
#[Description('Delete expired idempotency keys (24h) and old request logs')]
class PruneBillingData extends Command
{
    public function handle(): int
    {
        $keys = IdempotencyKey::withoutGlobalScopes()
            ->where('created_at', '<', now()->subHours(Idempotency::RETENTION_HOURS))
            ->delete();

        $logs = RequestLog::query()
            ->where('created_at', '<', now()->subDays((int) config('billing.request_log_retention_days')))
            ->delete();

        $this->info("Pruned {$keys} idempotency keys and {$logs} request logs.");

        return self::SUCCESS;
    }
}
