<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Quote;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class QuotesRelationManager extends RelationManager
{
    protected static string $relationship = 'quotes';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Quotes');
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
                TextColumn::make('number')->label('Quote')->placeholder(__('Draft'))->description(fn (Quote $q) => $q->id),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))
                    ->color(fn (string $state) => match ($state) {
                        'open' => 'info', 'accepted' => 'success', 'canceled' => 'gray', default => 'warning',
                    }),
                TextColumn::make('amount_total')->label('Total')->formatStateUsing(fn ($state, Quote $q) => Money::format((int) $state, $q->currency)),
                TextColumn::make('expires_at')->label('Expires')->localDateTime()->placeholder('-'),
                TextColumn::make('created_at')->label('Created')->localDateTime()->sortable(),
            ])
            ->recordUrl(fn (Quote $q) => QuoteResource::getUrl('view', ['record' => $q]))
            ->emptyStateHeading(__('No quotes'));
    }
}
