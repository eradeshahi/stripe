<?php

namespace App\Filament\Resources\TestClocks\RelationManagers;

use App\Billing\Enums\SubscriptionStatus;
use App\Models\Customer;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CustomersRelationManager extends RelationManager
{
    protected static string $relationship = 'customers';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Customers and subscriptions');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('subscriptions'))
            ->defaultSort('created_at')
            ->columns([
                TextColumn::make('name')->placeholder('-')->weight('medium'),
                TextColumn::make('email')->placeholder('-'),
                TextColumn::make('id')->label('ID')->copyable(),
                TextColumn::make('subscriptions')->label('Subscriptions')->badge()->color('gray')
                    ->state(fn (Customer $record) => $record->subscriptions
                        ->map(fn ($s) => $s->id.': '.($s->status instanceof SubscriptionStatus ? $s->status->value : $s->status))
                        ->all())
                    ->placeholder(__('None')),
                TextColumn::make('deleted_at')->label('Deleted')->localDateTime()->placeholder('-'),
            ])
            ->emptyStateHeading(__('No customers attached'));
    }
}
