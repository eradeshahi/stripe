<?php

namespace App\Billing\Services;

use App\Models\RequestLog;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Read-only API and webhook health for the active BillingContext. RequestLog is not auto-scoped, so it goes through forCurrentContext(). */
class DeveloperMetrics
{
    public const WINDOWS = ['24h' => 24, '7d' => 168];

    public static function since(string $window, CarbonImmutable $now): CarbonImmutable
    {
        return $now->subHours(self::WINDOWS[$window] ?? self::WINDOWS['24h']);
    }

    /** @return array{total: int, client_errors: int, server_errors: int, error_rate: float, avg_duration_ms: int} */
    public function apiRequests(string $window = '24h', ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        $row = RequestLog::query()->forCurrentContext()
            ->where('created_at', '>=', self::since($window, $now))->where('created_at', '<=', $now)
            ->selectRaw('count(*) as total, sum(case when status between 400 and 499 then 1 else 0 end) as client_errors, sum(case when status >= 500 then 1 else 0 end) as server_errors, avg(duration_ms) as avg_ms')
            ->first();

        $total = (int) $row->total;
        $client = (int) $row->client_errors;
        $server = (int) $row->server_errors;

        return [
            'total' => $total,
            'client_errors' => $client,
            'server_errors' => $server,
            'error_rate' => $total > 0 ? round(($client + $server) / $total * 100, 1) : 0.0,
            'avg_duration_ms' => (int) round((float) $row->avg_ms),
        ];
    }

    /** @return array{succeeded: int, failed: int, pending: int} */
    public function webhookDeliveries(string $window = '24h', ?CarbonImmutable $now = null): array
    {
        $counts = WebhookDelivery::query()
            ->where('created_at', '>=', self::since($window, $now ?? CarbonImmutable::now()))
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return ['succeeded' => (int) ($counts['succeeded'] ?? 0), 'failed' => (int) ($counts['failed'] ?? 0), 'pending' => (int) ($counts['pending'] ?? 0)];
    }

    /**
     * Endpoints that are disabled, have recent failures, or are currently failing, worst first.
     *
     * @return Collection<string, array<string, mixed>> keyed by endpoint id
     */
    public function endpointHealth(string $window = '24h', ?CarbonImmutable $now = null): Collection
    {
        $since = self::since($window, $now ?? CarbonImmutable::now());

        $stats = WebhookDelivery::query()
            ->where('created_at', '>=', $since)
            ->selectRaw("webhook_endpoint_id, count(*) as total, sum(case when status = 'failed' then 1 else 0 end) as failed, sum(case when status = 'pending' then 1 else 0 end) as pending")
            ->groupBy('webhook_endpoint_id')->get()->keyBy('webhook_endpoint_id');

        return WebhookEndpoint::query()->orderBy('url')->get()
            ->map(function (WebhookEndpoint $endpoint) use ($stats) {
                $row = $stats->get($endpoint->id);

                return [
                    'id' => $endpoint->id,
                    'url' => $endpoint->url,
                    'status' => $endpoint->isEnabled() ? 'enabled' : 'disabled',
                    'disabled_reason' => $endpoint->disabled_reason,
                    'deliveries' => (int) ($row->total ?? 0),
                    'failed' => (int) ($row->failed ?? 0),
                    'pending' => (int) ($row->pending ?? 0),
                    'failing_since' => $endpoint->first_failure_at,
                ];
            })
            ->filter(fn (array $row) => $row['status'] === 'disabled' || $row['failed'] > 0 || $row['failing_since'] !== null)
            ->sortBy([['status', 'asc'], ['failed', 'desc']])
            ->keyBy('id');
    }
}
