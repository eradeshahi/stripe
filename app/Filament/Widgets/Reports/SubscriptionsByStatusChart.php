<?php

namespace App\Filament\Widgets\Reports;

use App\Billing\Services\ReportingService;
use App\Billing\Support\Locale;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;

class SubscriptionsByStatusChart extends ChartWidget
{
    // No polling: a chart refreshing every 5 seconds would count as activity and defeat the idle timeout.
    protected ?string $pollingInterval = null;

    use UsesReportFilters;

    public function getHeading(): string|Htmlable|null
    {
        return __('Subscriptions by status');
    }

    public function getDescription(): string|Htmlable|null
    {
        return __('At the end of each month.');
    }

    private const COLORS = [
        'active' => '#16a34a', 'trialing' => '#0ea5e9', 'past_due' => '#f59e0b', 'unpaid' => '#ea580c',
        'paused' => '#94a3b8', 'incomplete' => '#a78bfa', 'canceled' => '#dc2626', 'incomplete_expired' => '#64748b',
    ];

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '280px';

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        [$from, $to] = $this->reportRange();
        $rows = app(ReportingService::class)->subscriptionsByStatus($from, $to, $this->reportCurrency());
        $datasets = [];

        foreach (self::COLORS as $status => $color) {
            $counts = array_map(fn (array $row) => $row['statuses'][$status], $rows);

            if (array_sum($counts) > 0) {
                $datasets[] = ['label' => Locale::isPersian() ? Locale::value($status) : ucfirst(str_replace('_', ' ', $status)), 'data' => $counts, 'backgroundColor' => $color, 'stack' => 'status'];
            }
        }

        return ['datasets' => $datasets, 'labels' => array_map(fn (array $row) => $this->monthLabel($row['month']), $rows)];
    }

    protected function getOptions(): array
    {
        return ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true]]];
    }
}
