<?php

namespace App\Filament\Resources\WebhookDeliveries;

use App\Billing\Support\Locale;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\WebhookDeliveries\Pages\ManageWebhookDeliveries;
use App\Filament\Resources\WebhookEndpoints\WebhookEndpointManager;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class WebhookDeliveryResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = WebhookDelivery::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::DEVELOPERS;

    protected static ?int $navigationSort = 22;

    protected static ?string $navigationLabel = 'Webhook deliveries';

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
        return parent::getEloquentQuery()->with(['event', 'endpoint', 'deliveryAttempts']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('id')->label('Delivery'),
            TextEntry::make('event.type')->label('Event'),
            TextEntry::make('endpoint.url')->label('Endpoint'),
            TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state)),
            TextEntry::make('trigger'),
            TextEntry::make('last_error')->placeholder('-'),
            ViewEntry::make('attempt_list')->label('Attempts')->columnSpanFull()
                ->view('filament.webhooks.delivery-attempts')
                ->viewData(fn (WebhookDelivery $record) => [
                    'attempts' => $record->deliveryAttempts,
                    'payload' => json_encode($record->event?->payload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->localDateTime()->sortable(),
                TextColumn::make('event.type')->label('Event')->searchable(),
                TextColumn::make('endpoint.url')->label('Endpoint')->limit(40),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color(fn (string $state) => match ($state) {
                    'succeeded' => 'success', 'failed' => 'danger', default => 'warning',
                }),
                TextColumn::make('attempts')->numeric(),
                TextColumn::make('response_status')->label('HTTP')->placeholder('-'),
                TextColumn::make('next_attempt_at')->label('Next attempt')->since()->placeholder('-'),
                TextColumn::make('trigger')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(['pending' => __('Pending'), 'succeeded' => __('Succeeded'), 'failed' => __('Failed')]),
                SelectFilter::make('webhook_endpoint_id')->label('Endpoint')
                    ->options(fn () => WebhookEndpoint::query()->pluck('url', 'id')->all()),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('resend')->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn () => Gate::allows('developers.write'))
                    ->requiresConfirmation()->modalDescription(__('Sends the same event again to this endpoint.'))
                    ->action(function (WebhookDelivery $record, Action $action): void {
                        ServiceCall::run($action, fn () => app(WebhookEndpointManager::class)->resend($record->event, $record->endpoint));

                        Notification::make()->success()->title(__('Delivery queued'))->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageWebhookDeliveries::route('/')];
    }
}
