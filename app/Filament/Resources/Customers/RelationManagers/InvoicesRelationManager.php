<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Support\Locale;
use App\Filament\Resources\Invoices\InvoiceDraftActions;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\Currencies;
use App\Models\Invoice;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class InvoicesRelationManager extends RelationManager
{
    protected static string $relationship = 'invoices';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Invoices');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10, 25])
            ->columns([
                TextColumn::make('total')->state(fn (Invoice $i) => Currencies::format($i->total, $i->currency)),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (InvoiceStatus $state) => Locale::value($state->value, true))
                    ->color(fn (InvoiceStatus $state) => match ($state) {
                        InvoiceStatus::Paid => 'success',
                        InvoiceStatus::Open => 'warning',
                        InvoiceStatus::Uncollectible => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('number')->placeholder(__('Draft'))->copyable(),
                TextColumn::make('amount_remaining')->label('Remaining')->state(fn (Invoice $i) => Currencies::format($i->amount_remaining, $i->currency)),
                TextColumn::make('due_date')->localDateTime()->placeholder('-'),
                TextColumn::make('created_at')->localDateTime()->sortable(),
            ])
            ->headerActions([InvoiceDraftActions::create($this->getOwnerRecord()->getKey())])
            ->recordUrl(fn (Invoice $i) => InvoiceResource::getUrl('view', ['record' => $i]))
            ->emptyStateHeading(__('No invoices'));
    }
}
