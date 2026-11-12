<?php

namespace App\Filament\Resources\SubscriptionSchedules;

use App\Billing\Support\Locale;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Resources\SubscriptionSchedules\Pages\ListSubscriptionSchedules;
use App\Filament\Resources\SubscriptionSchedules\Pages\ViewSubscriptionSchedule;
use App\Filament\Support\NavGroups;
use App\Models\Price;
use App\Models\SubscriptionSchedule;
use App\Models\SubscriptionSchedulePhase;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class SubscriptionScheduleResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = SubscriptionSchedule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 11;

    protected static ?string $navigationParentItem = SubscriptionResource::class;

    protected static ?string $navigationLabel = 'Subscription schedules';

    protected static ?string $modelLabel = 'subscription schedule';

    private const COLORS = [
        'active' => 'success', 'not_started' => 'info', 'completed' => 'gray', 'released' => 'gray', 'canceled' => 'gray',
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
        return parent::getEloquentQuery()->with(['customer', 'phases'])->withCount('phases');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')->label('ID')->copyable()->searchable()->limit(20),
                TextColumn::make('customer')->state(fn (SubscriptionSchedule $r) => $r->customer?->name ?: $r->customer?->email ?: $r->customer_id)
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas(
                        'customer',
                        fn (Builder $q) => $q->whereLike('email', "%{$search}%")->orWhereLike('name', "%{$search}%"),
                    )),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => Locale::value($state, true))
                    ->color(fn ($state) => self::COLORS[$state] ?? 'gray'),
                TextColumn::make('phase')->state(fn (SubscriptionSchedule $r) => $r->current_phase_position !== null
                    ? __('Phase :current of :total', ['current' => Locale::digits($r->current_phase_position + 1), 'total' => Locale::digits($r->phases_count)])
                    : __(':count phases', ['count' => Locale::digits($r->phases_count)])),
                TextColumn::make('end_behavior')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color('gray'),
                TextColumn::make('subscription_id')->label('Subscription')->placeholder('-')->copyable(),
                TextColumn::make('start_date')->localDateTime()->sortable(),
                TextColumn::make('created_at')->localDateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    SubscriptionSchedule::NOT_STARTED => __('Not started'), SubscriptionSchedule::ACTIVE => __('Active'),
                    SubscriptionSchedule::COMPLETED => __('Completed'), SubscriptionSchedule::RELEASED => __('Released'),
                    SubscriptionSchedule::CANCELED => __('Canceled'),
                ]),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $date = fn (string $name) => TextEntry::make($name)->localDateTime()->placeholder('-');

        return $schema->components([
            Section::make(__('Schedule'))->columns(3)->schema([
                TextEntry::make('id')->label('ID')->copyable(),
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn ($state) => Locale::value($state, true))
                    ->color(fn ($state) => self::COLORS[$state] ?? 'gray'),
                TextEntry::make('customer')->state(fn (SubscriptionSchedule $r) => $r->customer?->name ?: $r->customer?->email ?: $r->customer_id),
                TextEntry::make('subscription_id')->label('Subscription')->placeholder('-')->copyable(),
                TextEntry::make('released_subscription_id')->label('Released subscription')->placeholder('-')->copyable(),
                TextEntry::make('end_behavior')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color('gray'),
                $date('start_date'),
                $date('released_at'),
                $date('canceled_at'),
                $date('completed_at'),
            ]),
            Section::make(__('Phases'))->schema([
                View::make('filament.schedules.phases')
                    ->viewData(fn (SubscriptionSchedule $record) => ['schedule' => $record, 'phases' => static::phaseRows($record)]),
            ]),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public static function phaseRows(SubscriptionSchedule $schedule): array
    {
        $prices = Price::query()->with('product')->whereIn('id', $schedule->phases->flatMap(fn ($p) => collect($p->items)->pluck('price'))->unique())->get()->keyBy('id');

        return $schedule->phases->map(fn (SubscriptionSchedulePhase $phase) => [
            'position' => $phase->position,
            'current' => $schedule->status === SubscriptionSchedule::ACTIVE && $schedule->current_phase_position === $phase->position,
            'start' => $phase->start_date,
            'end' => $phase->end_date,
            'iterations' => $phase->iterations,
            'trial_end' => $phase->trial_end,
            'items' => collect($phase->items)->map(fn (array $i) => ($prices[$i['price']]?->product->name ?? $i['price']).($i['quantity'] !== null ? ' × '.$i['quantity'] : ' (metered)'))->all(),
        ])->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubscriptionSchedules::route('/'),
            'view' => ViewSubscriptionSchedule::route('/{record}'),
        ];
    }
}
