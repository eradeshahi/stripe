<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\MetricsService;
use App\Billing\Support\Money;
use App\Models\Subscription;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class UpcomingRenewals extends TableWidget
{
    protected static ?string $heading = 'Upcoming renewals (next 7 days)';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(MetricsService::class)->upcomingRenewals()->with('customer', 'items.price')->orderBy('current_period_end'))
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10])
            ->columns([
                TextColumn::make('customer.name')->label('Customer')->placeholder('-')
                    ->description(fn (Subscription $record) => $record->customer?->email),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => $state->value),
                TextColumn::make('amount')->label('Amount')
                    ->state(fn (Subscription $record) => Money::format(app(MetricsService::class)->renewalAmount($record), $record->currency)),
                TextColumn::make('current_period_end')->label('Renews')->dateTime(),
            ])
            ->emptyStateHeading('No renewals in the next 7 days');
    }
}
