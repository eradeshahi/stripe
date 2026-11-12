<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Resources\CreditNotes\CreditNoteResource;
use App\Models\CreditNote;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class CreditNotesRelationManager extends RelationManager
{
    protected static string $relationship = 'creditNotes';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Credit notes');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('invoice:id,number'))
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10, 25])
            ->columns([
                TextColumn::make('number')->label('Credit note')->description(fn (CreditNote $n) => $n->id),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))
                    ->color(fn (string $state) => $state === 'issued' ? 'success' : 'gray'),
                TextColumn::make('total')->formatStateUsing(fn ($state, CreditNote $n) => Money::format((int) $state, $n->currency)),
                TextColumn::make('invoice.number')->label('Invoice')->placeholder('-'),
                TextColumn::make('reason')->formatStateUsing(fn ($state) => Locale::value($state, true))->placeholder('-'),
                TextColumn::make('created_at')->label('Created')->localDateTime()->sortable(),
            ])
            ->recordUrl(fn (CreditNote $n) => CreditNoteResource::getUrl('view', ['record' => $n]))
            ->emptyStateHeading(__('No credit notes'));
    }
}
