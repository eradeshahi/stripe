<?php

namespace App\Billing\Support;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\WebhookDelivery;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Platform-wide aggregates for billing:health and GET /health. Counts only: never ids, names or amounts.
 * Lag checks look at live mode only, where no test clock can freeze time.
 */
class HealthCheck
{
    private const ENGINE_LAST_RUN_KEY = 'billing:health:engine_last_run';

    public function recordEngineRun(): void
    {
        Cache::forever(self::ENGINE_LAST_RUN_KEY, now()->getTimestamp());
    }

    /** @return array{status: string, checked_at: int, checks: array<string, array<string, mixed>>} */
    public function report(): array
    {
        try {
            $checks = [
                'scheduler' => $this->scheduler(),
                'queue' => $this->queue(),
                'webhooks' => $this->webhooks(),
                'dunning' => $this->dunning(),
            ];
        } catch (Throwable $e) {
            report($e);
            $checks = ['database' => ['ok' => false]];
        }

        $healthy = collect($checks)->every(fn (array $check) => $check['ok']);

        return ['status' => $healthy ? 'ok' : 'unhealthy', 'checked_at' => now()->getTimestamp(), 'checks' => $checks];
    }

    private function scheduler(): array
    {
        $lastRun = Cache::get(self::ENGINE_LAST_RUN_KEY);
        $age = $lastRun === null ? null : now()->getTimestamp() - (int) $lastRun;

        return [
            'ok' => $age !== null && $age <= (int) config('billing.health.scheduler_stale_seconds'),
            'engine_last_run_at' => $lastRun === null ? null : (int) $lastRun,
            'age_seconds' => $age,
        ];
    }

    private function queue(): array
    {
        $backlog = collect([config('billing.webhooks.queue'), 'default'])
            ->unique()
            ->mapWithKeys(fn (string $queue) => [$queue => Queue::size($queue)]);

        $failed = config('queue.failed.driver') === 'database-uuids'
            ? DB::connection(config('queue.failed.database'))->table(config('queue.failed.table'))->where('failed_at', '>=', now()->subDay())->count()
            : null;

        return [
            'ok' => $backlog->every(fn (int $size) => $size <= (int) config('billing.health.max_queue_backlog')),
            'backlog' => $backlog->all(),
            'failed_jobs_last_24h' => $failed,
        ];
    }

    private function webhooks(): array
    {
        $pending = WebhookDelivery::withoutGlobalScopes()->where('status', 'pending');
        $overdue = (clone $pending)->where('next_attempt_at', '<=', $this->lagCutoff())->count();

        return [
            'ok' => $overdue === 0,
            'pending' => $pending->count(),
            'overdue' => $overdue,
            'failed_last_24h' => WebhookDelivery::withoutGlobalScopes()->where('status', 'failed')->where('updated_at', '>=', now()->subDay())->count(),
        ];
    }

    private function dunning(): array
    {
        $open = Invoice::withoutGlobalScopes()->where('livemode', true)->where('status', InvoiceStatus::Open)->whereNull('dunning_ended_at')->whereNull('collection_paused_at');

        $overdueInvoices = (clone $open)->where('next_payment_request_at', '<=', $this->lagCutoff())->count();
        $overdueRenewals = Subscription::withoutGlobalScopes()->where('livemode', true)
            ->whereIn('status', SubscriptionStatus::billable())
            ->where('current_period_end', '<=', $this->lagCutoff())
            ->count();

        return [
            'ok' => $overdueInvoices === 0 && $overdueRenewals === 0,
            'past_due_subscriptions' => Subscription::withoutGlobalScopes()->where('livemode', true)->where('status', SubscriptionStatus::PastDue)->count(),
            'invoices_in_dunning' => (clone $open)->whereNotNull('dunning_started_at')->count(),
            'overdue_payment_requests' => $overdueInvoices,
            'overdue_renewals' => $overdueRenewals,
        ];
    }

    /** Work due before this moment should already have been picked up by the scheduler and queue. */
    private function lagCutoff(): CarbonInterface
    {
        return now()->subMinutes((int) config('billing.health.lag_minutes'));
    }
}
