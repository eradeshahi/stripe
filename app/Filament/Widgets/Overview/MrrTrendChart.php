<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\MetricsSnapshots;
use App\Billing\Support\Money;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class MrrTrendChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected ?string $heading = 'MRR, last 12 months';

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
                'label' => 'MRR ('.strtoupper($data['currency']).')',
                'data' => array_map(fn (array $point) => $point['mrr'] / $unit, $data['mrr_trend']),
                'fill' => true,
                'tension' => 0.3,
            ]],
            'labels' => array_column($data['mrr_trend'], 'label'),
        ];
    }
}
