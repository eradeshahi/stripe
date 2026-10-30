<?php

namespace App\Console\Commands;

use App\Billing\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:webhooks:dispatch-due')]
#[Description('Queue webhook deliveries whose retry time has come')]
class DispatchDueWebhooks extends Command
{
    public function handle(): int
    {
        $count = 0;

        WebhookDelivery::withoutGlobalScopes()
            ->where('status', 'pending')
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit(1000)
            ->pluck('id')
            ->each(function (string $id) use (&$count): void {
                DeliverWebhook::dispatch($id);
                $count++;
            });

        $this->info("Dispatched {$count} due webhook deliveries.");

        return self::SUCCESS;
    }
}
