<?php

namespace App\Filament\Resources\WebhookEndpoints;

use App\Billing\Support\EventCatalog;
use App\Billing\Support\LocalDate;
use App\Billing\Support\Locale;
use App\Filament\Concerns\TranslatesResourceLabels;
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
    use TranslatesResourceLabels;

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
        $wildcards = __('Wildcards');
        $groups = [$wildcards => ['*' => __('All events')]];

        foreach (EventCatalog::TYPES as $type) {
            $family = Str::before($type, '.');
            $groups[$wildcards]["{$family}.*"] = __(':family events (:pattern)', ['family' => ucfirst(Locale::value($family, true)), 'pattern' => "{$family}.*"]);
            $groups[$family][$type] = $type;
        }

        return $groups;
    }

    /** @return list<mixed> */
    public static function formFields(bool $editing): array
    {
        return [
            TextInput::make('url')->label('Endpoint URL')->required()->url()->maxLength(2048)
                ->placeholder(__('https://example.com/billing/webhooks'))
                ->helperText($editing ? __('Changing the URL issues a new signing secret.') : __('Live endpoints must use https.')),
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
                    ->formatStateUsing(fn ($state) => Locale::value(Str::before($state, ' (')).(str_contains($state, ' (') ? ' ('.Str::after($state, ' (') : ''))
                    ->state(fn (WebhookEndpoint $r) => $r->isEnabled() ? 'Enabled' : 'Disabled'.($r->disabled_reason ? " ({$r->disabled_reason})" : ''))
                    ->color(fn (string $state) => $state === 'Enabled' ? 'success' : 'danger'),
                TextColumn::make('enabled_events')->label('Events')
                    ->state(fn (WebhookEndpoint $r) => in_array('*', $r->enabled_events ?? [], true) ? __('All events') : __(':count events', ['count' => Locale::digits(count($r->enabled_events ?? []))])),
                TextColumn::make('secret_rotation')->label('Secret')
                    ->state(fn (WebhookEndpoint $r) => $r->previousSecretActive() ? __('Rotating until :date', ['date' => LocalDate::format($r->previous_secret_expires_at, 'M j H:i')]) : 'Active')
                    ->formatStateUsing(fn ($state) => Locale::value($state))->badge()->color(fn (string $state) => $state === 'Active' ? 'gray' : 'warning'),
                TextColumn::make('last_success_at')->label('Last success')->since()->placeholder(__('Never')),
                TextColumn::make('first_failure_at')->label('Failing since')->since()->placeholder('-')->color('danger'),
            ])
            ->filters([
                SelectFilter::make('status')->options(['enabled' => __('Enabled'), 'disabled' => __('Disabled')]),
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

                            Notification::make()->success()->title(__('Test event :id queued', ['id' => $event->id]))->send();
                        }),
                    SensitiveAction::protect(Action::make('revealSecret'))->label('Reveal secret')->icon(Heroicon::OutlinedEye)->visible($writable)
                        ->requiresConfirmation()->modalDescription(__('Revealing the signing secret is recorded in the audit log.'))
                        ->action(fn (WebhookEndpoint $record, $livewire) => $livewire->replaceMountedAction('reveal', [
                            'secret' => app(WebhookEndpointManager::class)->revealSecret($record),
                        ])),
                    SensitiveAction::protect(Action::make('rotateSecret'), [
                        Select::make('expire_in_hours')->label('Keep accepting the old secret')
                            ->options([0 => __('No, expire it now'), 1 => __('For 1 hour'), 6 => __('For 6 hours'), 24 => __('For 24 hours')])
                            ->default(24)->required(),
                    ])->label('Roll secret')->icon(Heroicon::OutlinedArrowPath)->visible($writable)
                        ->action(function (WebhookEndpoint $record, array $data, $livewire): void {
                            $rotated = app(WebhookEndpointManager::class)->rotate($record, (int) $data['expire_in_hours']);

                            $livewire->replaceMountedAction('reveal', ['secret' => $rotated->secret]);
                        }),
                    Action::make('toggle')->visible($writable)
                        ->label(fn (WebhookEndpoint $r) => $r->isEnabled() ? __('Disable') : __('Enable'))
                        ->icon(fn (WebhookEndpoint $r) => $r->isEnabled() ? Heroicon::OutlinedPause : Heroicon::OutlinedPlay)
                        ->action(fn (WebhookEndpoint $record, Action $action) => ServiceCall::run($action, fn () => app(WebhookEndpointManager::class)
                            ->setDisabled($record, $record->isEnabled()))),
                    Action::make('delete')->icon(Heroicon::OutlinedTrash)->color('danger')->visible($writable)
                        ->requiresConfirmation()->modalDescription(__('Pending deliveries to this endpoint are abandoned.'))
                        ->action(fn (WebhookEndpoint $record) => app(WebhookEndpointManager::class)->delete($record)),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageWebhookEndpoints::route('/')];
    }
}
