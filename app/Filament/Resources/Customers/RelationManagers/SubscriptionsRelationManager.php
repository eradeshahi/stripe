<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Enums\SubscriptionStatus;
use App\Filament\Resources\Subscriptions\SubscriptionForm;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SubscriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptions';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('items'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')->label('Subscription')->copyable(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (SubscriptionStatus $state) => $state->value)
                    ->color(fn (SubscriptionStatus $state) => match ($state) {
                        SubscriptionStatus::Active => 'success',
                        SubscriptionStatus::Trialing, SubscriptionStatus::Paused => 'info',
                        SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid, SubscriptionStatus::Incomplete => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('items_count')->label('Items'),
                TextColumn::make('current_period_end')->label('Renews / ends')->localDateTime()->placeholder('-'),
                IconColumn::make('cancel_at_period_end')->label('Cancels at period end')->boolean(),
                TextColumn::make('created_at')->localDateTime(),
            ])
            ->headerActions([SubscriptionForm::action($this->getOwnerRecord())])
            ->emptyStateHeading(__('No subscriptions'));
    }
}
