<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\MetricsService;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\Support\Htmlable;

class ArAging extends TableWidget
{
    use InteractsWithPageFilters;

    protected function getTableHeading(): string|Htmlable|null
    {
        return __('Collections: open invoices by days past due');
    }

    public function table(Table $table): Table
    {
        $aging = fn () => app(MetricsService::class)->arAging($this->pageFilters['currency'] ?? null);

        $trials = app(MetricsService::class)->trialConversion();

        return $table
            ->description($trials['rate'] === null
                ? __('Trial conversion: no trials ended in the last 30 days')
                : __('Trial conversion: :converted of :ended trials ended in the last 30 days (:rate%)', ['converted' => Locale::digits($trials['converted']), 'ended' => Locale::digits($trials['ended']), 'rate' => Locale::digits($trials['rate'])]))
            ->records(fn () => collect($aging()['buckets'])->keyBy('key')->all())
            ->paginated(false)
            ->columns([
                TextColumn::make('label')->label('Past due')->formatStateUsing(fn ($state) => __($state)),
                TextColumn::make('invoices')->label('Invoices')->numeric(),
                TextColumn::make('amount')->label('Remaining')
                    ->formatStateUsing(fn ($state) => Money::format((int) $state, $aging()['currency'])),
            ])
            ->emptyStateHeading(__('No open invoices'));
    }
}
