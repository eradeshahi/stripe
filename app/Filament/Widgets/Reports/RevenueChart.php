<?php

namespace App\Filament\Widgets\Reports;

use App\Billing\Services\ReportingService;
use Filament\Widgets\ChartWidget;

class RevenueChart extends ChartWidget
{
    use UsesReportFilters;

    protected ?string $heading = 'Revenue by month';

    protected ?string $description = 'Paid invoices; net is after refunds and post-payment credit notes.';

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
                ['label' => 'Gross ('.strtoupper($currency).')', 'data' => $series('gross'), 'backgroundColor' => '#a5b4fc'],
                ['label' => 'Net', 'data' => $series('net'), 'backgroundColor' => '#4f46e5'],
            ],
            'labels' => array_map($this->monthLabel(...), $months),
        ];
    }
}
