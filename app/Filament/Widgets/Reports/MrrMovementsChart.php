<?php

namespace App\Filament\Widgets\Reports;

use App\Billing\Services\ReportingService;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;

class MrrMovementsChart extends ChartWidget
{
    // No polling: a chart refreshing every 5 seconds would count as activity and defeat the idle timeout.
    protected ?string $pollingInterval = null;

    use UsesReportFilters;

    public function getHeading(): string|Htmlable|null
    {
        return __('MRR movements');
    }

    public function getDescription(): string|Htmlable|null
    {
        return __('New, expansion and reactivation add to MRR; contraction and churn take away.');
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
        $rows = app(ReportingService::class)->mrrByMonth($from, $to, $currency);
        $series = fn (string $field, int $sign = 1) => array_map(fn (array $row) => $sign * $this->major($row[$field], $currency), $rows);

        return [
            'datasets' => [
                ['label' => __('New'), 'data' => $series('new'), 'backgroundColor' => '#16a34a', 'stack' => 'mrr'],
                ['label' => __('Expansion'), 'data' => $series('expansion'), 'backgroundColor' => '#4ade80', 'stack' => 'mrr'],
                ['label' => __('Reactivation'), 'data' => $series('reactivation'), 'backgroundColor' => '#0ea5e9', 'stack' => 'mrr'],
                ['label' => __('Contraction'), 'data' => $series('contraction', -1), 'backgroundColor' => '#f59e0b', 'stack' => 'mrr'],
                ['label' => __('Churn'), 'data' => $series('churn', -1), 'backgroundColor' => '#dc2626', 'stack' => 'mrr'],
            ],
            'labels' => array_map(fn (array $row) => $this->monthLabel($row['month']), $rows),
        ];
    }

    protected function getOptions(): array
    {
        return ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true]]];
    }
}
