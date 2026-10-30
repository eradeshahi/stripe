<?php

namespace App\Filament\Resources\Meters\Pages;

use App\Filament\Resources\Meters\MeterResource;
use App\Filament\Resources\Meters\Widgets\MeterUsageChart;
use Filament\Resources\Pages\ViewRecord;

class ViewMeter extends ViewRecord
{
    protected static string $resource = MeterResource::class;

    protected function getHeaderActions(): array
    {
        return [MeterResource::toggleAction()->after(fn () => $this->record->refresh())];
    }

    protected function getFooterWidgets(): array
    {
        return [MeterUsageChart::class];
    }

    public function getFooterWidgetsColumns(): int|array
    {
        return 1;
    }
}
