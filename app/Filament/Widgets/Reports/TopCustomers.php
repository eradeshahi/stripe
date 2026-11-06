<?php

namespace App\Filament\Widgets\Reports;

use App\Billing\Services\ReportingService;
use App\Billing\Support\Money;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\Support\Htmlable;

class TopCustomers extends TableWidget
{
    use UsesReportFilters;

    protected function getTableHeading(): string|Htmlable|null
    {
        return __('Top customers by revenue');
    }

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $rows = function (): array {
            [$from, $to] = $this->reportRange();

            return collect(app(ReportingService::class)->topCustomers($from, $to, $this->reportCurrency()))->keyBy('customer')->all();
        };
        $money = fn ($state, string $field) => Money::format((int) $state, $this->reportCurrency());

        return $table
            ->records($rows)
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label('Customer')->placeholder('-')->description(fn (array $record) => $record['email'] ?? $record['customer']),
                TextColumn::make('invoices_paid')->label('Invoices')->numeric(),
                TextColumn::make('gross')->label('Gross')->formatStateUsing(fn ($state) => $money($state, 'gross')),
                TextColumn::make('refunds')->label('Refunds')->formatStateUsing(fn ($state) => $money($state, 'refunds')),
                TextColumn::make('credit_notes')->label('Credit notes')->formatStateUsing(fn ($state) => $money($state, 'credit_notes')),
                TextColumn::make('net')->label('Net')->weight('bold')->formatStateUsing(fn ($state) => $money($state, 'net')),
            ])
            ->emptyStateHeading(__('No revenue in this period'));
    }
}
