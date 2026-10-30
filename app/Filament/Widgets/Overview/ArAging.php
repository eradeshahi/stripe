<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\MetricsService;
use App\Billing\Support\Money;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;

class ArAging extends TableWidget
{
    use InteractsWithPageFilters;

    protected static ?string $heading = 'Collections: open invoices by days past due';

    public function table(Table $table): Table
    {
        $aging = fn () => app(MetricsService::class)->arAging($this->pageFilters['currency'] ?? null);

        $trials = app(MetricsService::class)->trialConversion();

        return $table
            ->description($trials['rate'] === null
                ? 'Trial conversion: no trials ended in the last 30 days'
                : "Trial conversion: {$trials['converted']} of {$trials['ended']} trials ended in the last 30 days ({$trials['rate']}%)")
            ->records(fn () => collect($aging()['buckets'])->keyBy('key')->all())
            ->paginated(false)
            ->columns([
                TextColumn::make('label')->label('Past due'),
                TextColumn::make('invoices')->label('Invoices')->numeric(),
                TextColumn::make('amount')->label('Remaining')
                    ->formatStateUsing(fn ($state) => Money::format((int) $state, $aging()['currency'])),
            ])
            ->emptyStateHeading('No open invoices');
    }
}
