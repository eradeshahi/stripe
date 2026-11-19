<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\MetricsSnapshots;
use App\Billing\Support\Money;
use App\Filament\Support\MonthLabel;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Contracts\Support\Htmlable;

class MrrTrendChart extends ChartWidget
{
    // No polling: a chart refreshing every 5 seconds would count as activity and defeat the idle timeout.
    protected ?string $pollingInterval = null;

    use InteractsWithPageFilters;

    public function getHeading(): string|Htmlable|null
    {
        return __('MRR, last 12 months');
    }

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '260px';

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $data = app(MetricsSnapshots::class)->overview($this->pageFilters['currency'] ?? null);
        $unit = 10 ** Money::digits($data['currency']);

        return [
            'datasets' => [[
                'label' => __('MRR').' ('.strtoupper($data['currency']).')',
                'data' => array_map(fn (array $point) => $point['mrr'] / $unit, $data['mrr_trend']),
                'fill' => true,
                'tension' => 0.3,
            ]],
            'labels' => array_map(fn (array $point) => MonthLabel::of($point['month']), $data['mrr_trend']),
        ];
    }
}
