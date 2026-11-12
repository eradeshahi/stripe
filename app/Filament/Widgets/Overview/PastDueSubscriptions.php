<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\MetricsService;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Subscription;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\Support\Htmlable;

class PastDueSubscriptions extends TableWidget
{
    protected function getTableHeading(): string|Htmlable|null
    {
        return __('Past due subscriptions');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Subscription::query()->whereIn('status', [SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid])
                ->with('customer', 'items.price')->orderBy('current_period_end'))
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10])
            ->columns([
                TextColumn::make('customer.name')->label('Customer')->placeholder('-')
                    ->description(fn (Subscription $record) => $record->customer?->email),
                TextColumn::make('status')->badge()->color('danger')->formatStateUsing(fn ($state) => Locale::value($state->value, true)),
                TextColumn::make('amount')->label('Amount')
                    ->state(fn (Subscription $record) => Money::format(app(MetricsService::class)->renewalAmount($record), $record->currency)),
                TextColumn::make('current_period_end')->label('Period ends')->localDateTime(),
            ])
            ->recordUrl(fn (Subscription $record) => SubscriptionResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading(__('No past due subscriptions'));
    }
}
