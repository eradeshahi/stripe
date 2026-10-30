<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\WebhookEndpoint;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:webhooks:prune')]
#[Description('Delete events (and their deliveries) past the retention window and clear expired previous secrets')]
class PruneWebhookData extends Command
{
    public function handle(): int
    {
        $events = Event::withoutGlobalScopes()
            ->where('created_at', '<', now()->subDays((int) config('billing.webhooks.event_retention_days')))
            ->delete();

        WebhookEndpoint::withoutGlobalScopes()
            ->whereNotNull('previous_secret')
            ->where('previous_secret_expires_at', '<', now())
            ->update(['previous_secret' => null, 'previous_secret_expires_at' => null]);

        $this->info("Pruned {$events} events.");

        return self::SUCCESS;
    }
}
