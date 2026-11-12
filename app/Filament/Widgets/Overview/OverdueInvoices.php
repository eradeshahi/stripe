<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\MetricsService;
use App\Billing\Support\Money;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\Invoice;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\Support\Htmlable;

class OverdueInvoices extends TableWidget
{
    protected function getTableHeading(): string|Htmlable|null
    {
        return __('Failed and overdue invoices');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(MetricsService::class)->overdueInvoices()->with('customer')->orderBy('due_date'))
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10])
            ->columns([
                TextColumn::make('number')->label('Invoice')->placeholder('-')->description(fn (Invoice $record) => $record->id),
                TextColumn::make('customer.name')->label('Customer')->placeholder('-')
                    ->description(fn (Invoice $record) => $record->customer?->email),
                TextColumn::make('amount_remaining')->label('Remaining')
                    ->formatStateUsing(fn ($state, Invoice $record) => Money::format((int) $state, $record->currency)),
                TextColumn::make('attempt_count')->label('Failed attempts')->placeholder('0'),
                TextColumn::make('due_date')->label('Due')->localDateTime()->placeholder('-'),
            ])
            ->recordUrl(fn (Invoice $record) => InvoiceResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading(__('Nothing overdue'));
    }
}
