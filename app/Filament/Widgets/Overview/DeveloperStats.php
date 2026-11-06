<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\DeveloperMetrics;
use App\Billing\Support\Locale;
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
        $label = $window === '7d' ? __('last 7 days') : __('last 24 hours');
        $metrics = app(DeveloperMetrics::class);
        $api = $metrics->apiRequests($window);
        $hooks = $metrics->webhookDeliveries($window);
        $deliveries = array_sum($hooks);

        return [
            Stat::make(__('API requests'), Locale::number($api['total']))->description(__(':ms ms average, :window', ['ms' => Locale::digits($api['avg_duration_ms']), 'window' => $label])),
            Stat::make(__('API error rate'), Locale::digits($api['error_rate']).'%')
                ->description(__(':client client (4xx), :server server (5xx)', ['client' => Locale::digits($api['client_errors']), 'server' => Locale::digits($api['server_errors'])]))
                ->color($api['error_rate'] > 5 ? 'danger' : 'gray'),
            Stat::make(__('Webhook deliveries'), Locale::number($deliveries))
                ->description(__(':delivered delivered, :pending pending, :window', ['delivered' => Locale::digits($hooks['succeeded']), 'pending' => Locale::digits($hooks['pending']), 'window' => $label])),
            Stat::make(__('Webhook failures'), Locale::number($hooks['failed']))
                ->description($deliveries > 0 ? __(':rate% of deliveries', ['rate' => Locale::digits(round($hooks['failed'] / $deliveries * 100, 1))]) : __('No deliveries'))
                ->color($hooks['failed'] > 0 ? 'danger' : 'gray'),
        ];
    }
}
