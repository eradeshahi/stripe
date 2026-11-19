<?php

namespace App\Console\Commands;

use App\Billing\Services\MetricsService;
use App\Models\Event;
use App\Models\WebhookDelivery;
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
        $cutoff = now()->subDays((int) config('billing.webhooks.event_retention_days'));

        // Report history (MRR movements, subscriptions by status, failed attempts) is replayed from these types.
        $reportTypes = [...MetricsService::SUBSCRIPTION_EVENTS, 'invoice.payment_failed'];

        $events = Event::withoutGlobalScopes()
            ->where('created_at', '<', $cutoff)
            ->whereNotIn('type', $reportTypes)
            ->delete();

        $events += Event::withoutGlobalScopes()
            ->where('created_at', '<', now()->subDays(max((int) config('billing.webhooks.report_event_retention_days'), (int) config('billing.webhooks.event_retention_days'))))
            ->whereIn('type', $reportTypes)
            ->delete();

        // The report events kept longer do not keep their delivery history.
        WebhookDelivery::withoutGlobalScopes()->where('created_at', '<', $cutoff)->delete();

        WebhookEndpoint::withoutGlobalScopes()
            ->whereNotNull('previous_secret')
            ->where('previous_secret_expires_at', '<', now())
            ->update(['previous_secret' => null, 'previous_secret_expires_at' => null]);

        $this->info("Pruned {$events} events.");

        return self::SUCCESS;
    }
}
