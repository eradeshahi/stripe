<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Support\Locale;
use App\Filament\Resources\Subscriptions\SubscriptionForm;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Subscription;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class SubscriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptions';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Subscriptions');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('items.price.product'))
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10, 25])
            ->columns([
                TextColumn::make('product')->label('Product')
                    ->state(fn (Subscription $s) => $s->items->first()?->price?->product?->name ?? $s->id)
                    ->description(fn (Subscription $s) => $s->items->count() > 1 ? __('and :count more', ['count' => Locale::digits($s->items->count() - 1)]) : $s->id),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (SubscriptionStatus $state) => Locale::value($state->value, true))
                    ->color(fn (SubscriptionStatus $state) => match ($state) {
                        SubscriptionStatus::Active => 'success',
                        SubscriptionStatus::Trialing, SubscriptionStatus::Paused => 'info',
                        SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid, SubscriptionStatus::Incomplete => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('current_period_end')->label('Renews / ends')->localDateTime()->placeholder('-'),
                IconColumn::make('cancel_at_period_end')->label('Cancels at period end')->boolean()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->localDateTime()->sortable(),
            ])
            ->headerActions([SubscriptionForm::action($this->getOwnerRecord())])
            ->recordUrl(fn (Subscription $s) => SubscriptionResource::getUrl('view', ['record' => $s]))
            ->emptyStateHeading(__('No subscriptions'));
    }
}
