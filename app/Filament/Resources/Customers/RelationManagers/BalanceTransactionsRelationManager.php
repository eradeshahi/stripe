<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Support\Locale;
use App\Filament\Support\Currencies;
use App\Models\CustomerBalanceTransaction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class BalanceTransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'balanceTransactions';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Balance transactions');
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
                TextColumn::make('created_at')->localDateTime()->sortable(),
                TextColumn::make('type')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color('gray'),
                TextColumn::make('amount')->state(fn (CustomerBalanceTransaction $t) => Currencies::format($t->amount, $t->currency))
                    ->color(fn (CustomerBalanceTransaction $t) => $t->amount < 0 ? 'success' : 'warning')->alignEnd(),
                TextColumn::make('ending_balance')->state(fn (CustomerBalanceTransaction $t) => Currencies::format($t->ending_balance, $t->currency))->alignEnd(),
                TextColumn::make('description')->placeholder('-')->limit(60),
                TextColumn::make('invoice_id')->label('Invoice')->placeholder('-')->toggleable(),
            ])
            ->emptyStateHeading(__('No balance transactions'));
    }
}
