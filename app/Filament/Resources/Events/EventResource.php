<?php

namespace App\Filament\Resources\Events;

use App\Billing\Support\EventCatalog;
use App\Billing\Support\Locale;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Events\Pages\ManageEvents;
use App\Filament\Resources\WebhookEndpoints\WebhookEndpointManager;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Models\Event;
use App\Models\WebhookEndpoint;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class EventResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = Event::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::DEVELOPERS;

    protected static ?int $navigationSort = 21;

    protected static ?string $navigationLabel = 'Events';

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

    /** Same window as GET /v1/events. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('created_at', '>=', now()->subDays((int) config('billing.webhooks.event_retention_days')));
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('type')->badge()->formatStateUsing(fn ($state) => Locale::value($state)),
            TextEntry::make('id')->copyable(),
            TextEntry::make('created_at')->localDateTime(),
            TextEntry::make('request_id')->label('API request')->placeholder(__('Not caused by an API request')),
            TextEntry::make('pending_webhooks')->label('Pending deliveries'),
            TextEntry::make('api_version'),
            ViewEntry::make('deliveries_list')->label('Deliveries')->columnSpanFull()
                ->view('filament.webhooks.event-deliveries')
                ->viewData(fn (Event $record) => ['deliveries' => $record->deliveries()->with('endpoint')->latest()->get()]),
            ViewEntry::make('payload')->label('Event data')->columnSpanFull()
                ->view('filament.dashboard.json')
                ->viewData(fn (Event $record) => ['json' => self::json($record->payload())]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('type')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->searchable(),
                TextColumn::make('id')->label('ID')->searchable()->copyable(),
                TextColumn::make('object_id')->label('Object')->searchable()->toggleable(),
                TextColumn::make('pending_webhooks')->label('Pending')->numeric(),
                TextColumn::make('created_at')->localDateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')->multiple()->searchable()
                    ->options(array_combine([...EventCatalog::TYPES, EventCatalog::TEST_TYPE], [...EventCatalog::TYPES, EventCatalog::TEST_TYPE])),
                SelectFilter::make('delivery')->label('Delivery')
                    ->options(['failed' => __('Has failed deliveries'), 'pending' => __('Awaiting delivery'), 'succeeded' => __('Delivered')])
                    ->query(fn (Builder $query, array $data) => $data['value']
                        ? $query->whereHas('deliveries', fn (Builder $q) => $q->where('status', $data['value']))
                        : $query),
                Filter::make('created')->schema([
                    DatePicker::make('from'), DatePicker::make('until'),
                ])->query(fn (Builder $query, array $data) => $query
                    ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                    ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('resend')->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn () => Gate::allows('developers.write'))
                    ->schema([
                        Select::make('webhook_endpoint')->label('Endpoint')->required()
                            ->options(fn () => WebhookEndpoint::query()->where('status', 'enabled')->pluck('url', 'id')->all()),
                    ])
                    ->action(function (Event $record, array $data, Action $action): void {
                        $endpoint = WebhookEndpoint::query()->findOrFail($data['webhook_endpoint']);

                        ServiceCall::run($action, fn () => app(WebhookEndpointManager::class)->resend($record, $endpoint));

                        Notification::make()->success()->title(__('Delivery queued'))->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageEvents::route('/')];
    }
}
