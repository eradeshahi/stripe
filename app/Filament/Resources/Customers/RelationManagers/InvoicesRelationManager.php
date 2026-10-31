<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\InvoiceDraftActions;
use App\Filament\Support\Currencies;
use App\Models\Invoice;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class InvoicesRelationManager extends RelationManager
{
    protected static string $relationship = 'invoices';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')->placeholder(__('Draft'))->copyable(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (InvoiceStatus $state) => $state->value)
                    ->color(fn (InvoiceStatus $state) => match ($state) {
                        InvoiceStatus::Paid => 'success',
                        InvoiceStatus::Open => 'warning',
                        InvoiceStatus::Uncollectible => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('total')->state(fn (Invoice $i) => Currencies::format($i->total, $i->currency))->alignEnd(),
                TextColumn::make('amount_remaining')->label('Remaining')->state(fn (Invoice $i) => Currencies::format($i->amount_remaining, $i->currency))->alignEnd(),
                TextColumn::make('due_date')->localDateTime()->placeholder('-'),
                TextColumn::make('created_at')->localDateTime(),
            ])
            ->headerActions([InvoiceDraftActions::create($this->getOwnerRecord()->getKey())])
            ->emptyStateHeading(__('No invoices'));
    }
}
