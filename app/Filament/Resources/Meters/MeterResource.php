<?php

namespace App\Filament\Resources\Meters;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\AuditLogger;
use App\Billing\Services\BillingMeterService;
use App\Billing\Support\Locale;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Meters\Pages\ListMeters;
use App\Filament\Resources\Meters\Pages\ViewMeter;
use App\Filament\Support\NavGroups;
use App\Models\BillingMeter;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class MeterResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = BillingMeter::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Meters';

    protected static ?string $modelLabel = 'meter';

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
        return parent::getEloquentQuery()->withCount('events')->withMax('events', 'timestamp');
    }

    /** Runs a meter service call as an authorized, audited dashboard mutation. */
    public static function mutate(string $action, ?BillingMeter $meter, string $success, Closure $change): ?BillingMeter
    {
        abort_unless(Gate::allows('billing.write'), 403);

        $before = $meter ? ['status' => $meter->status, 'display_name' => $meter->display_name] : null;

        try {
            $updated = $change(app(BillingMeterService::class), $meter);
        } catch (BillingException $e) {
            Notification::make()->danger()->title($e->dashboardMessage())->send();

            return null;
        }

        app(AuditLogger::class)->record("billing_meter.{$action}", $updated, $before, ['status' => $updated->status, 'display_name' => $updated->display_name]);
        Notification::make()->success()->title($success)->send();

        return $updated;
    }

    public static function toggleAction(): Action
    {
        $inactive = fn (BillingMeter $m) => $m->status !== 'active';

        return Action::make('toggle')
            ->label(fn (BillingMeter $r) => $inactive($r) ? __('Reactivate') : __('Deactivate'))
            ->icon(fn (BillingMeter $r) => $inactive($r) ? Heroicon::OutlinedPlay : Heroicon::OutlinedPause)
            ->color(fn (BillingMeter $r) => $inactive($r) ? 'success' : 'warning')
            ->requiresConfirmation()
            ->modalDescription(fn (BillingMeter $r) => $inactive($r) ? __('New events will be accepted again.') : __('The meter stops accepting new events.'))
            ->visible(fn () => Gate::allows('billing.write'))
            ->action(fn (BillingMeter $record) => $inactive($record)
                ? static::mutate('reactivated', $record, 'Meter reactivated', fn (BillingMeterService $s, BillingMeter $m) => $s->reactivate($m))
                : static::mutate('deactivated', $record, 'Meter deactivated', fn (BillingMeterService $s, BillingMeter $m) => $s->deactivate($m)));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('display_name')->label('Name')->searchable()->weight('medium'),
                TextColumn::make('event_name')->label('Event name')->searchable()->fontFamily('mono'),
                TextColumn::make('aggregation')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color('gray'),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color(fn (string $state) => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('events_count')->label('Events')->numeric()->sortable(),
                TextColumn::make('events_max_timestamp')->label('Last event')->since()->placeholder(__('Never'))->sortable(),
                TextColumn::make('created_at')->localDateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([SelectFilter::make('status')->options(['active' => __('Active'), 'inactive' => __('Inactive')])])
            ->recordActions([ViewAction::make(), static::toggleAction()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Meter'))->columns(3)->schema([
                TextEntry::make('id')->label('ID')->copyable(),
                TextEntry::make('display_name')->label('Name'),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color(fn (string $state) => $state === 'active' ? 'success' : 'gray'),
                TextEntry::make('event_name')->fontFamily('mono')->copyable(),
                TextEntry::make('aggregation')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color('gray'),
                TextEntry::make('event_time_window')->placeholder(__('none')),
                TextEntry::make('customer_key')->label('Customer key in payload')->fontFamily('mono'),
                TextEntry::make('value_key')->label('Value key in payload')->fontFamily('mono'),
                TextEntry::make('events_count')->label('Events')->numeric(),
                TextEntry::make('events_max_timestamp')->label('Last event')->since()->placeholder(__('Never')),
                TextEntry::make('deactivated_at')->localDateTime()->placeholder('-'),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMeters::route('/'),
            'view' => ViewMeter::route('/{record}'),
        ];
    }
}
