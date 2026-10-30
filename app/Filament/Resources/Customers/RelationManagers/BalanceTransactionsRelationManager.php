<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Filament\Support\Currencies;
use App\Models\CustomerBalanceTransaction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class BalanceTransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'balanceTransactions';

    protected static ?string $title = 'Balance transactions';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('amount')->state(fn (CustomerBalanceTransaction $t) => Currencies::format($t->amount, $t->currency))
                    ->color(fn (CustomerBalanceTransaction $t) => $t->amount < 0 ? 'success' : 'warning')->alignEnd(),
                TextColumn::make('ending_balance')->state(fn (CustomerBalanceTransaction $t) => Currencies::format($t->ending_balance, $t->currency))->alignEnd(),
                TextColumn::make('description')->placeholder('-')->limit(60),
                TextColumn::make('invoice_id')->label('Invoice')->placeholder('-')->toggleable(),
            ])
            ->emptyStateHeading('No balance transactions');
    }
}
