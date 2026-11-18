<?php

namespace App\Filament\Resources\PaymentGateways;

use App\Billing\Payments\Gateways\CredentialField;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\GatewayRegistry;
use App\Billing\Payments\Providers\SandboxProvider;
use App\Billing\Support\BillingContext;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\PaymentGateways\Pages\ManagePaymentGateways;
use App\Filament\Support\NavGroups;
use App\Filament\Support\SensitiveAction;
use App\Filament\Support\ServiceCall;
use App\Models\PaymentGateway;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Settings > Payment gateways: the account's own connections. Credentials are never shown, only masked hints. */
class PaymentGatewayResource extends Resource
{
    use AuthorizesByRole;
    use TranslatesResourceLabels;

    protected static ?string $model = PaymentGateway::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 60;

    protected static ?string $navigationLabel = 'Payment gateways';

    protected static ?string $modelLabel = 'payment gateway';

    protected static function writeAbility(): string
    {
        return 'settings.write';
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

    /** @return list<TextInput> one input per credential; secrets are password inputs */
    public static function credentialInputs(GatewayDefinition $definition, string $prefix, bool $editing): array
    {
        $simulated = ! app(BillingContext::class)->livemode() && SandboxProvider::simulates($definition);

        return array_map(function (CredentialField $field) use ($prefix, $editing, $simulated) {
            $input = TextInput::make("{$prefix}.{$field->name}")->label($field->label)->maxLength(4096)
                ->required($field->required && ! $editing && ! $simulated)
                ->helperText($editing ? __('Leave empty to keep the current value.') : ($simulated ? __('Optional in test mode: test payments of this gateway are simulated and never reach it.') : $field->help));

            return $field->secret ? $input->password()->autocomplete('new-password') : $input;
        }, $definition->credentials);
    }

    /** Stored optional credentials that can be deleted; null when there are none. */
    private static function removeInput(PaymentGateway $record): ?CheckboxList
    {
        $options = [];

        foreach ($record->definition()->credentials as $field) {
            if (! $field->required && filled($record->credentials[$field->name] ?? null)) {
                $options[$field->name] = $field->label;
            }
        }

        return $options === [] ? null : CheckboxList::make('remove_credentials')->label(__('Remove these optional credentials'))->options($options);
    }

    /** @return list<mixed> */
    public static function settingsFields(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(100),
            Toggle::make('active')->default(true),
            Toggle::make('is_default')->label('Default gateway')
                ->helperText(__('Used when several gateways can collect a payment and the customer is not asked to choose.')),
            TagsInput::make('currencies')->placeholder(__('All currencies of the driver'))
                ->helperText(__('Optional: only collect these currencies (ISO codes such as irr or usd).')),
        ];
    }

    public static function table(Table $table): Table
    {
        $writable = fn (): bool => Gate::allows('settings.write');

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('driver')->badge()
                    ->formatStateUsing(fn (string $state) => app(GatewayRegistry::class)->definition($state)?->label ?? __('Driver not installed')),
                IconColumn::make('active')->boolean(),
                IconColumn::make('is_default')->label('Default')->boolean(),
                TextColumn::make('test_payments')->label('Test payments')->badge()
                    ->visible(fn () => ! app(BillingContext::class)->livemode())
                    ->state(fn (PaymentGateway $r) => $r->definition() && SandboxProvider::simulates($r->definition()) ? __('Simulated') : __('Gateway sandbox'))
                    ->color(fn (string $state) => $state === __('Simulated') ? 'warning' : 'info'),
                TextColumn::make('currencies')->badge()->placeholder(__('All'))->formatStateUsing(fn ($state) => strtoupper((string) $state)),
                TextColumn::make('webhook_url')->label('Webhook URL')->copyable()->placeholder('-')
                    ->state(fn (PaymentGateway $r) => $r->definition()?->supports(GatewayCapability::Webhook) ? $r->webhookUrl() : null),
                TextColumn::make('webhook_registration')->label('Webhook')->badge()->placeholder(__('Manual'))
                    ->state(fn (PaymentGateway $r) => $r->webhook_registration['status'] ?? null)
                    ->formatStateUsing(fn (string $state) => $state === 'registered' ? __('Registered automatically') : __('Registration failed'))
                    ->color(fn (string $state) => $state === 'registered' ? 'success' : 'danger')
                    ->tooltip(fn (PaymentGateway $r) => $r->webhook_registration['error'] ?? null),
                TextColumn::make('created_at')->dateTime()->toggleable(),
            ])
            ->recordActions([
                Action::make('edit')->icon(Heroicon::OutlinedPencilSquare)->visible(fn (PaymentGateway $r) => $writable() && $r->definition() !== null)
                    ->schema(static::settingsFields())
                    ->fillForm(fn (PaymentGateway $r) => ['name' => $r->name, 'active' => $r->active, 'is_default' => $r->is_default, 'currencies' => $r->currencies ?? []])
                    ->action(fn (PaymentGateway $record, array $data, Action $action) => ServiceCall::run(
                        $action, fn () => app(PaymentGatewayManager::class)->update($record, $data), 'Payment gateway saved',
                    )),
                ActionGroup::make([
                    SensitiveAction::protect(Action::make('credentials'), fn (PaymentGateway $record) => $record->definition()
                        ? [...static::credentialInputs($record->definition(), 'credentials', true), static::removeInput($record)] : [])
                        ->label('Update credentials')->icon(Heroicon::OutlinedKey)
                        ->visible(fn (PaymentGateway $r) => $writable() && $r->definition() !== null)
                        ->modalDescription(fn (PaymentGateway $r) => __('Current values: :hints', ['hints' => collect($r->credentialHints())->map(fn ($v, $k) => "{$k}: {$v}")->implode(', ') ?: '-']))
                        ->action(fn (PaymentGateway $record, array $data, Action $action) => ServiceCall::run(
                            $action, fn () => app(PaymentGatewayManager::class)->updateCredentials($record, (array) ($data['credentials'] ?? []), (array) ($data['remove_credentials'] ?? [])), 'Credentials updated',
                        )),
                    SensitiveAction::protect(Action::make('register_webhook'))->label('Register webhook')->icon(Heroicon::OutlinedLink)
                        ->visible(fn (PaymentGateway $r) => $writable() && ($r->definition()?->supports(GatewayCapability::WebhookRegistration) ?? false))
                        ->modalDescription(__('Creates the webhook endpoint at the gateway with this connection\'s credentials and stores its credential. An endpoint already pointing at this connection is replaced.'))
                        ->action(fn (PaymentGateway $record, Action $action) => static::notifyRegistration(ServiceCall::run(
                            $action, fn () => app(PaymentGatewayManager::class)->registerWebhook($record),
                        ))),
                    Action::make('delete')->icon(Heroicon::OutlinedTrash)->color('danger')->visible($writable)
                        ->requiresConfirmation()->modalDescription(__('Customers can no longer pay through this gateway. Saved payment methods of this gateway stop being charged.'))
                        ->action(fn (PaymentGateway $record, Action $action) => ServiceCall::run(
                            $action, fn () => app(PaymentGatewayManager::class)->delete($record), 'Payment gateway deleted',
                        )),
                ]),
            ]);
    }

    /** After connecting or registering: whether the webhook endpoint now exists at the gateway, and why not. */
    public static function notifyRegistration(?PaymentGateway $gateway): void
    {
        $registration = $gateway?->webhook_registration;

        if ($registration === null) {
            return;
        }

        $registration['status'] === 'registered'
            ? Notification::make()->success()->title(__('Webhook registered at the gateway'))->send()
            : Notification::make()->warning()->title(__('The webhook could not be registered automatically'))->body($registration['error'])->persistent()->send();
    }

    public static function getPages(): array
    {
        return ['index' => ManagePaymentGateways::route('/')];
    }
}
