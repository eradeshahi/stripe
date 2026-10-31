<?php

namespace App\Filament\Resources\WebhookEndpoints;

use App\Billing\Support\EventCatalog;
use App\Filament\Resources\WebhookDeliveries\WebhookDeliveryResource;
use App\Filament\Resources\WebhookEndpoints\Pages\ManageWebhookEndpoints;
use App\Filament\Support\NavGroups;
use App\Filament\Support\SensitiveAction;
use App\Filament\Support\ServiceCall;
use App\Models\WebhookEndpoint;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use UnitEnum;

class WebhookEndpointResource extends Resource
{
    protected static ?string $model = WebhookEndpoint::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::DEVELOPERS;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Webhooks';

    protected static ?string $modelLabel = 'webhook endpoint';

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

    /** @return array<string, array<string, string>> wildcards first, then one group per event family */
    public static function eventOptions(): array
    {
        $groups = ['Wildcards' => ['*' => 'All events']];

        foreach (EventCatalog::TYPES as $type) {
            $family = Str::before($type, '.');
            $groups['Wildcards']["{$family}.*"] = ucfirst(str_replace('_', ' ', $family))." events ({$family}.*)";
            $groups[$family][$type] = $type;
        }

        return $groups;
    }

    /** @return list<mixed> */
    public static function formFields(bool $editing): array
    {
        return [
            TextInput::make('url')->label('Endpoint URL')->required()->url()->maxLength(2048)
                ->placeholder('https://example.com/billing/webhooks')
                ->helperText($editing ? 'Changing the URL issues a new signing secret.' : 'Live endpoints must use https.'),
            Select::make('enabled_events')->label('Events')->multiple()->searchable()->required()
                ->options(static::eventOptions()),
            Textarea::make('description')->rows(2)->maxLength(5000),
        ];
    }

    public static function table(Table $table): Table
    {
        $writable = fn (): bool => Gate::allows('developers.write');

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('url')->searchable()->limit(60)->tooltip(fn (WebhookEndpoint $r) => $r->url),
                TextColumn::make('description')->limit(40)->placeholder('-')->toggleable(),
                TextColumn::make('status')->badge()
                    ->state(fn (WebhookEndpoint $r) => $r->isEnabled() ? 'Enabled' : 'Disabled'.($r->disabled_reason ? " ({$r->disabled_reason})" : ''))
                    ->color(fn (string $state) => $state === 'Enabled' ? 'success' : 'danger'),
                TextColumn::make('enabled_events')->label('Events')
                    ->state(fn (WebhookEndpoint $r) => in_array('*', $r->enabled_events ?? [], true) ? 'All events' : count($r->enabled_events ?? []).' events'),
                TextColumn::make('secret_rotation')->label('Secret')
                    ->state(fn (WebhookEndpoint $r) => $r->previousSecretActive() ? 'Rotating until '.$r->previous_secret_expires_at->format('M j H:i') : 'Active')
                    ->badge()->color(fn (string $state) => $state === 'Active' ? 'gray' : 'warning'),
                TextColumn::make('last_success_at')->label('Last success')->since()->placeholder('Never'),
                TextColumn::make('first_failure_at')->label('Failing since')->since()->placeholder('-')->color('danger'),
            ])
            ->filters([
                SelectFilter::make('status')->options(['enabled' => 'Enabled', 'disabled' => 'Disabled']),
            ])
            ->recordActions([
                SensitiveAction::protect(Action::make('edit'), static::formFields(true))->icon(Heroicon::OutlinedPencilSquare)->visible($writable)
                    ->fillForm(fn (WebhookEndpoint $r) => [
                        'url' => $r->url, 'enabled_events' => $r->enabled_events, 'description' => $r->description,
                    ])
                    ->action(function (WebhookEndpoint $record, array $data, Action $action, $livewire): void {
                        $updated = ServiceCall::run($action, fn () => app(WebhookEndpointManager::class)->update($record, $data));

                        if ($updated->revealSecret) {
                            $livewire->replaceMountedAction('reveal', ['secret' => $updated->secret]);
                        }
                    }),
                ActionGroup::make([
                    Action::make('deliveries')->icon(Heroicon::OutlinedQueueList)
                        ->url(fn (WebhookEndpoint $r) => WebhookDeliveryResource::getUrl('index', [
                            'tableFilters' => ['webhook_endpoint_id' => ['value' => $r->id]],
                        ])),
                    Action::make('sendTest')->label('Send test event')->icon(Heroicon::OutlinedPaperAirplane)
                        ->visible(fn (WebhookEndpoint $r) => $writable() && $r->isEnabled())
                        ->action(function (WebhookEndpoint $record): void {
                            $event = app(WebhookEndpointManager::class)->sendTest($record);

                            Notification::make()->success()->title("Test event {$event->id} queued")->send();
                        }),
                    SensitiveAction::protect(Action::make('revealSecret'))->label('Reveal secret')->icon(Heroicon::OutlinedEye)->visible($writable)
                        ->requiresConfirmation()->modalDescription('Revealing the signing secret is recorded in the audit log.')
                        ->action(fn (WebhookEndpoint $record, $livewire) => $livewire->replaceMountedAction('reveal', [
                            'secret' => app(WebhookEndpointManager::class)->revealSecret($record),
                        ])),
                    SensitiveAction::protect(Action::make('rotateSecret'), [
                        Select::make('expire_in_hours')->label('Keep accepting the old secret')
                            ->options([0 => 'No, expire it now', 1 => 'For 1 hour', 6 => 'For 6 hours', 24 => 'For 24 hours'])
                            ->default(24)->required(),
                    ])->label('Roll secret')->icon(Heroicon::OutlinedArrowPath)->visible($writable)
                        ->action(function (WebhookEndpoint $record, array $data, $livewire): void {
                            $rotated = app(WebhookEndpointManager::class)->rotate($record, (int) $data['expire_in_hours']);

                            $livewire->replaceMountedAction('reveal', ['secret' => $rotated->secret]);
                        }),
                    Action::make('toggle')->visible($writable)
                        ->label(fn (WebhookEndpoint $r) => $r->isEnabled() ? 'Disable' : 'Enable')
                        ->icon(fn (WebhookEndpoint $r) => $r->isEnabled() ? Heroicon::OutlinedPause : Heroicon::OutlinedPlay)
                        ->action(fn (WebhookEndpoint $record, Action $action) => ServiceCall::run($action, fn () => app(WebhookEndpointManager::class)
                            ->setDisabled($record, $record->isEnabled()))),
                    Action::make('delete')->icon(Heroicon::OutlinedTrash)->color('danger')->visible($writable)
                        ->requiresConfirmation()->modalDescription('Pending deliveries to this endpoint are abandoned.')
                        ->action(fn (WebhookEndpoint $record) => app(WebhookEndpointManager::class)->delete($record)),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageWebhookEndpoints::route('/')];
    }
}
