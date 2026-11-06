<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\DeveloperMetrics;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\Support\Htmlable;

class FailingEndpoints extends TableWidget
{
    use InteractsWithPageFilters;

    protected function getTableHeading(): string|Htmlable|null
    {
        return __('Webhook endpoints needing attention');
    }

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->records(fn () => app(DeveloperMetrics::class)->endpointHealth($this->pageFilters['window'] ?? '24h')->all())
            ->paginated(false)
            ->columns([
                TextColumn::make('url')->label('Endpoint')->description(fn (array $record) => $record['id']),
                TextColumn::make('status')->badge()
                    ->color(fn (string $state) => $state === 'enabled' ? 'warning' : 'danger')
                    ->formatStateUsing(fn (string $state, array $record) => $state === 'enabled' ? __('Failing') : __('Disabled').($record['disabled_reason'] ? " ({$record['disabled_reason']})" : '')),
                TextColumn::make('deliveries')->label('Deliveries')->numeric(),
                TextColumn::make('failed')->label('Failed')->numeric(),
                TextColumn::make('pending')->label('Pending')->numeric(),
                TextColumn::make('failing_since')->label('Failing since')->since()->placeholder('-'),
            ])
            ->emptyStateHeading(__('All webhook endpoints are healthy'));
    }
}
