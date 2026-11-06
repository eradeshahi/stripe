<?php

namespace App\Filament\Resources\Subscriptions;

use App\Billing\Support\Money;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Filament\Support\NavGroups;
use App\Models\Subscription;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class SubscriptionResource extends Resource
{
    use AuthorizesByRole;

    protected static ?string $model = Subscription::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 10;

    public const STATUS_COLORS = [
        'active' => 'success',
        'trialing' => 'info',
        'past_due' => 'danger',
        'unpaid' => 'danger',
        'paused' => 'warning',
        'incomplete' => 'warning',
        'canceled' => 'gray',
        'incomplete_expired' => 'gray',
    ];

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['customer', 'items.price.product']);
    }

    public static function describeCustomer(Subscription $subscription): string
    {
        $customer = $subscription->customer;

        return $customer?->name ? "{$customer->name} ({$customer->email})" : (string) ($customer?->email ?? $subscription->customer_id);
    }

    public static function describePlan(Subscription $subscription): string
    {
        return $subscription->items->map(fn ($i) => $i->price->product->name.($i->quantity !== null ? " × {$i->quantity}" : ' (metered)'))->implode(', ');
    }

    public static function describeAmount(Subscription $subscription): string
    {
        $licensed = $subscription->items->reject(fn ($i) => $i->price->isMetered());
        $total = $licensed->sum(fn ($i) => $i->price->amountForQuantity((int) $i->quantity, $subscription->currency));
        [$interval, $count] = $subscription->items->isEmpty() ? [null, 1] : $subscription->interval();
        $every = $interval ? ($count > 1 ? " / {$count} {$interval->value}s" : " / {$interval->value}") : '';

        return Money::format($total, $subscription->currency).$every;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')->label('ID')->copyable()->searchable()->limit(18),
                TextColumn::make('customer_id')->label('Customer')
                    ->state(fn (Subscription $r) => static::describeCustomer($r))
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas(
                        'customer',
                        fn (Builder $q) => $q->whereLike('email', "%{$search}%")->orWhereLike('name', "%{$search}%"),
                    ))
                    ->wrap(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => str_replace('_', ' ', $state->value))
                    ->color(fn ($state) => self::STATUS_COLORS[$state->value] ?? 'gray'),
                TextColumn::make('plan')->state(fn (Subscription $r) => static::describePlan($r))->wrap(),
                TextColumn::make('amount')->state(fn (Subscription $r) => static::describeAmount($r)),
                TextColumn::make('current_period_end')->label('Renews / ends')->dateTime()->sortable(),
                TextColumn::make('flags')->label('')->badge()->color('warning')
                    ->state(fn (Subscription $r) => collect([
                        $r->cancel_at_period_end || $r->cancel_at ? 'cancels' : null,
                        $r->isCollectionPaused() ? 'collection paused' : null,
                    ])->filter()->values()->all()),
                TextColumn::make('created_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $date = fn (string $name, ?string $label = null) => TextEntry::make($name)->label($label)->dateTime()->placeholder('-');

        return $schema->components([
            Section::make('Subscription')->columns(3)->schema([
                TextEntry::make('id')->label('ID')->copyable(),
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn ($state) => str_replace('_', ' ', $state->value))
                    ->color(fn ($state) => self::STATUS_COLORS[$state->value] ?? 'gray'),
                TextEntry::make('customer')->state(fn (Subscription $r) => static::describeCustomer($r)),
                TextEntry::make('amount')->state(fn (Subscription $r) => static::describeAmount($r)),
                TextEntry::make('collection_method')->formatStateUsing(fn ($state) => str_replace('_', ' ', $state->value)),
                TextEntry::make('latest_invoice_id')->label('Latest invoice')->placeholder('-')->copyable(),
                $date('start_date', 'Started'),
                $date('current_period_start', 'Period start'),
                $date('current_period_end', 'Period end'),
                $date('trial_end', 'Trial ends'),
                $date('cancel_at', 'Cancels at')
                    ->state(fn (Subscription $r) => $r->scheduledCancelAt()),
                $date('canceled_at'),
                $date('ended_at'),
                TextEntry::make('pause_collection')->label('Collection paused')
                    ->state(fn (Subscription $r) => $r->isCollectionPaused()
                        ? str_replace('_', ' ', $r->pause_collection_behavior).($r->pause_collection_resumes_at ? ' until '.$r->pause_collection_resumes_at->format('j M Y H:i') : '')
                        : null)
                    ->placeholder('No'),
                TextEntry::make('billing_thresholds')->label('Billing threshold')
                    ->state(fn (Subscription $r) => $r->billing_thresholds
                        ? Money::format($r->billing_thresholds['amount_gte'], $r->currency).($r->billing_thresholds['reset_billing_cycle_anchor'] ? ', restarts the period' : '')
                        : null)
                    ->placeholder('None'),
                TextEntry::make('schedule_id')->label('Schedule')->placeholder('-')->copyable(),
                TextEntry::make('description')->placeholder('-')->columnSpan(2),
            ]),
            Section::make('Items')->schema([
                RepeatableEntry::make('items')->hiddenLabel()->columns(4)->schema([
                    TextEntry::make('price.product.name')->label('Product'),
                    TextEntry::make('price_id')->label('Price')->copyable(),
                    TextEntry::make('quantity')->placeholder('metered'),
                    TextEntry::make('amount')->state(fn ($record) => $record->price->isMetered()
                        ? 'usage based'
                        : Money::format($record->price->amountForQuantity((int) $record->quantity, $record->subscription->currency), $record->subscription->currency)),
                ]),
            ]),
            Grid::make(['default' => 1, 'xl' => 2])->schema([
                Section::make('Upcoming invoice')->schema([
                    View::make('filament.subscriptions.upcoming-invoice')
                        ->viewData(fn (Subscription $record) => ['preview' => app(SubscriptionOperator::class)->upcoming($record)]),
                ]),
                Section::make('Timeline')->schema([
                    View::make('filament.subscriptions.timeline')
                        ->viewData(fn (Subscription $record) => ['events' => app(SubscriptionOperator::class)->timeline($record)]),
                ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubscriptions::route('/'),
            'view' => ViewSubscription::route('/{record}'),
        ];
    }
}
