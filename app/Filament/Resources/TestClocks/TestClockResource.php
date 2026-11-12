<?php

namespace App\Filament\Resources\TestClocks;

use App\Billing\Services\TestClockService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\LocalDate;
use App\Billing\Support\Locale;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\TestClocks\Pages\ListTestClocks;
use App\Filament\Resources\TestClocks\Pages\ViewTestClock;
use App\Filament\Resources\TestClocks\RelationManagers\CustomersRelationManager;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Models\TestClock;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class TestClockResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = TestClock::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 90;

    protected static ?string $navigationLabel = 'Test clocks';

    protected static ?string $modelLabel = 'test clock';

    protected static function writeAbility(): string
    {
        return 'developers.write';
    }

    /** Test clocks only exist in test mode, so the whole resource disappears in live mode. */
    public static function canAccess(): bool
    {
        return ! app(BillingContext::class)->livemode() && parent::canAccess();
    }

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
        return parent::getEloquentQuery()->withCount('customers');
    }

    public static function createAction(): Action
    {
        return Action::make('createClock')->label('Create test clock')->icon(Heroicon::OutlinedPlus)
            ->visible(fn () => Gate::allows('developers.write'))
            ->modalWidth('md')
            ->schema([
                TextInput::make('name')->maxLength(256),
                DateTimePicker::make('frozen_time')->required()->seconds(false)->default(now()),
            ])
            ->action(function (array $data, Action $action) {
                Gate::authorize('developers.write');

                $clock = ServiceCall::run($action, fn () => app(TestClockService::class)
                    ->create(CarbonImmutable::parse($data['frozen_time']), $data['name'] ?? null), 'Test clock created');

                return redirect(static::getUrl('view', ['record' => $clock]));
            });
    }

    public static function advanceAction(): Action
    {
        return Action::make('advance')->icon(Heroicon::OutlinedForward)->color('primary')
            ->visible(fn (TestClock $record) => ($record->status === 'ready' || $record->advanceInterrupted()) && Gate::allows('developers.write'))
            ->modalHeading(__('Advance test clock'))
            ->modalDescription(__('Replays renewals, grace windows, payment requests and dunning for the attached customers up to the chosen time.'))
            ->modalWidth('md')
            ->schema([
                DateTimePicker::make('frozen_time')->label('Advance to')->required()->seconds(false)
                    ->minDate(fn (TestClock $record) => $record->frozen_time->addMinute())
                    ->default(fn (TestClock $record) => $record->frozen_time->addMonth())
                    ->helperText(fn (TestClock $record) => __('Currently frozen at :date.', ['date' => LocalDate::dateTime($record->frozen_time)])),
            ])
            ->action(function (TestClock $record, array $data, Action $action): void {
                Gate::authorize('developers.write');

                $clock = ServiceCall::run($action, fn () => app(TestClockService::class)
                    ->advance($record, CarbonImmutable::parse($data['frozen_time'])));

                if ($clock->status === 'ready') {
                    Notification::make()->success()->title(__('Test clock advanced'))->send();
                } else {
                    Notification::make()->danger()->title(__('Advancing failed'))->body("The test clock is now {$clock->status}.")->send();
                }
            });
    }

    public static function deleteAction(): Action
    {
        return Action::make('delete')->icon(Heroicon::OutlinedTrash)->color('danger')
            ->visible(fn (TestClock $record) => ($record->status !== 'advancing' || $record->advanceInterrupted()) && Gate::allows('developers.write'))
            ->requiresConfirmation()
            ->modalDescription(__('The clock and every customer attached to it (with their subscriptions) are deleted.'))
            ->action(function (TestClock $record, Action $action) {
                Gate::authorize('developers.write');

                ServiceCall::run($action, fn () => app(TestClockService::class)->delete($record), 'Test clock deleted');

                return redirect(static::getUrl('index'));
            });
    }

    public static function statusColor(string $state): string
    {
        return match ($state) {
            'ready' => 'success',
            'advancing' => 'warning',
            'internal_failure' => 'danger',
            default => 'gray',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->placeholder(__('Untitled'))->weight('medium'),
                TextColumn::make('id')->label('ID')->searchable()->copyable()->toggleable(),
                TextColumn::make('frozen_time')->localDateTime()->sortable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color(fn (string $state) => static::statusColor($state)),
                TextColumn::make('customers_count')->label('Customers')->numeric()->sortable(),
                TextColumn::make('created_at')->localDateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([ViewAction::make(), static::advanceAction(), static::deleteAction()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Test clock'))->columns(3)->schema([
                TextEntry::make('id')->label('ID')->copyable(),
                TextEntry::make('name')->placeholder(__('Untitled')),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color(fn (string $state) => static::statusColor($state)),
                TextEntry::make('frozen_time')->localDateTime(),
                TextEntry::make('advancing_to')->localDateTime()->placeholder('-'),
                TextEntry::make('deletes_after')->localDateTime()->placeholder('-'),
            ]),
        ]);
    }

    public static function getRelations(): array
    {
        return [CustomersRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTestClocks::route('/'),
            'view' => ViewTestClock::route('/{record}'),
        ];
    }
}
