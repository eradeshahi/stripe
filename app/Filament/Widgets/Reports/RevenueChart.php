<?php

namespace App\Filament\Widgets\Reports;

use App\Billing\Services\ReportingService;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;

class RevenueChart extends ChartWidget
{
    // No polling: a chart refreshing every 5 seconds would count as activity and defeat the idle timeout.
    protected ?string $pollingInterval = null;

    use UsesReportFilters;

    public function getHeading(): string|Htmlable|null
    {
        return __('Revenue by month');
    }

    public function getDescription(): string|Htmlable|null
    {
        return __('Paid invoices; net is after refunds and post-payment credit notes.');
    }

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '280px';

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        [$from, $to] = $this->reportRange();
        $currency = $this->reportCurrency();
        $rows = collect(app(ReportingService::class)->revenueByMonth($from, $to, $currency))->keyBy('month');
        $months = app(ReportingService::class)->months($from, $to);
        $series = fn (string $field) => array_map(fn (string $month) => $this->major($rows[$month][$field] ?? 0, $currency), $months);

        return [
            'datasets' => [
                ['label' => __('Gross').' ('.strtoupper($currency).')', 'data' => $series('gross'), 'backgroundColor' => '#a5b4fc'],
                ['label' => __('Net'), 'data' => $series('net'), 'backgroundColor' => '#4f46e5'],
            ],
            'labels' => array_map($this->monthLabel(...), $months),
        ];
    }
}
