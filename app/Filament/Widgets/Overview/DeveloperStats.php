<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\DeveloperMetrics;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class DeveloperStats extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected ?string $pollingInterval = '60s';

    protected function getStats(): array
    {
        $window = $this->pageFilters['window'] ?? '24h';
        $label = $window === '7d' ? 'last 7 days' : 'last 24 hours';
        $metrics = app(DeveloperMetrics::class);
        $api = $metrics->apiRequests($window);
        $hooks = $metrics->webhookDeliveries($window);
        $deliveries = array_sum($hooks);

        return [
            Stat::make('API requests', number_format($api['total']))->description("{$api['avg_duration_ms']} ms average, $label"),
            Stat::make('API error rate', $api['error_rate'].'%')
                ->description("{$api['client_errors']} client (4xx), {$api['server_errors']} server (5xx)")
                ->color($api['error_rate'] > 5 ? 'danger' : 'gray'),
            Stat::make('Webhook deliveries', number_format($deliveries))
                ->description("{$hooks['succeeded']} delivered, {$hooks['pending']} pending, $label"),
            Stat::make('Webhook failures', number_format($hooks['failed']))
                ->description($deliveries > 0 ? round($hooks['failed'] / $deliveries * 100, 1).'% of deliveries' : 'No deliveries')
                ->color($hooks['failed'] > 0 ? 'danger' : 'gray'),
        ];
    }
}
