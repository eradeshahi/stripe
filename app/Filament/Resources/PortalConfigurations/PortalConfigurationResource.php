<?php

namespace App\Filament\Resources\PortalConfigurations;

use App\Billing\Services\PortalConfigurationService;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\PortalConfigurations\Pages\ManagePortalConfigurations;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Models\BillingPortalConfiguration;
use App\Models\Price;
use App\Models\Product;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class PortalConfigurationResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = BillingPortalConfiguration::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserCircle;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Customer portal';

    protected static ?string $modelLabel = 'portal configuration';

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

    /** @return list<mixed> */
    public static function formFields(): array
    {
        $prorations = ['none' => __('None'), 'create_prorations' => __('Create prorations'), 'always_invoice' => __('Invoice immediately')];

        return [
            Section::make(__('General'))->columns(2)->schema([
                TextInput::make('name')->maxLength(256),
                Toggle::make('active')->default(true)->inline(false),
                TextInput::make('default_return_url')->label('Return URL')->url()->columnSpanFull(),
                TextInput::make('business_profile.headline')->maxLength(60),
                TextInput::make('business_profile.privacy_policy_url')->label('Privacy policy URL')->url(),
                TextInput::make('business_profile.terms_of_service_url')->label('Terms of service URL')->url(),
            ]),
            Section::make(__('Invoices and profile'))->columns(2)->schema([
                Toggle::make('features.invoice_history.enabled')->label('Invoice history'),
                Toggle::make('features.customer_update.enabled')->label('Customers can update their details')->live(),
                CheckboxList::make('features.customer_update.allowed_updates')->columnSpanFull()
                    ->options(['name' => __('Name'), 'email' => __('Email'), 'phone' => __('Phone'), 'address' => __('Address'), 'shipping' => __('Shipping'), 'tax_id' => __('Tax ID')])
                    ->columns(3)->visible(fn (Get $get) => (bool) $get('features.customer_update.enabled')),
            ]),
            Section::make(__('Cancellation'))->columns(2)->schema([
                Toggle::make('features.subscription_cancel.enabled')->label('Customers can cancel')->live()->columnSpanFull(),
                Select::make('features.subscription_cancel.mode')->options(['at_period_end' => __('At period end'), 'immediately' => __('Immediately')])
                    ->default('at_period_end')->live(),
                Select::make('features.subscription_cancel.proration_behavior')->options(['none' => __('None'), 'create_prorations' => __('Create prorations')])
                    ->default('none'),
                Toggle::make('features.subscription_cancel.cancellation_reason.enabled')->label('Ask for a reason')->live(),
                CheckboxList::make('features.subscription_cancel.cancellation_reason.options')->label('Reasons')
                    ->options(array_combine(PortalConfigurationService::FEEDBACK, array_map(fn (string $r) => ucfirst(Locale::value($r, true)), PortalConfigurationService::FEEDBACK)))
                    ->columns(2)->visible(fn (Get $get) => (bool) $get('features.subscription_cancel.cancellation_reason.enabled')),
            ]),
            Section::make(__('Plan changes'))->columns(2)->schema([
                Toggle::make('features.subscription_update.enabled')->label('Customers can change plan')->live()->columnSpanFull(),
                CheckboxList::make('features.subscription_update.default_allowed_updates')->label('Allowed changes')
                    ->options(['price' => __('Price'), 'quantity' => __('Quantity'), 'promotion_code' => __('Promotion code')])->columns(3)->columnSpanFull(),
                Repeater::make('features.subscription_update.products')->label('Products customers can switch between')
                    ->columnSpanFull()->defaultItems(0)->addActionLabel(__('Add product'))->maxItems(10)->schema([
                        Select::make('product')->required()->live()->searchable()
                            ->options(fn () => Product::query()->pluck('name', 'id')->all()),
                        Select::make('prices')->multiple()->required()
                            ->options(fn (Get $get) => static::priceOptions((string) $get('product'))),
                        Toggle::make('adjustable_quantity.enabled')->label('Quantity adjustable')->live(),
                        TextInput::make('adjustable_quantity.minimum')->numeric()->minValue(0)->default(0)
                            ->visible(fn (Get $get) => (bool) $get('adjustable_quantity.enabled')),
                        TextInput::make('adjustable_quantity.maximum')->numeric()->minValue(1)->default(99)
                            ->visible(fn (Get $get) => (bool) $get('adjustable_quantity.enabled')),
                    ]),
                Select::make('features.subscription_update.proration_behavior')->options($prorations)->default('create_prorations'),
                Select::make('features.subscription_update.billing_cycle_anchor')->options(['unchanged' => __('Unchanged'), 'now' => __('Reset to now')])->default('unchanged'),
                Select::make('features.subscription_update.trial_update_behavior')->options(['end_trial' => __('End the trial'), 'continue_trial' => __('Continue the trial')])->default('end_trial'),
            ]),
            Section::make(__('Pause'))->schema([
                Toggle::make('features.subscription_pause.enabled')->label('Customers can pause collection'),
            ]),
        ];
    }

    /** @return array<string, string> */
    private static function priceOptions(string $productId): array
    {
        if ($productId === '') {
            return [];
        }

        return Price::query()->where('product_id', $productId)->where('type', 'recurring')->get()
            ->mapWithKeys(fn (Price $p) => [$p->id => trim(sprintf(
                '%s per %s',
                $p->unit_amount === null ? __('Tiered').' '.strtoupper((string) $p->currency) : Money::format($p->unit_amount, (string) $p->currency),
                $p->recurring_interval?->value,
            ))])->all();
    }

    /** @return array<string, mixed> */
    public static function formState(BillingPortalConfiguration $config): array
    {
        return [
            'name' => $config->name,
            'active' => $config->active,
            'default_return_url' => $config->default_return_url,
            'business_profile' => $config->business_profile ?? [],
            'features' => $config->features,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function save(?BillingPortalConfiguration $config, array $data): BillingPortalConfiguration
    {
        Gate::authorize('settings.write');

        $products = $data['features']['subscription_update']['products'] ?? [];
        $data['features']['subscription_update']['products'] = array_values($products);

        $service = app(PortalConfigurationService::class);

        return $config ? $service->update($config, $data) : $service->create($data);
    }

    public static function table(Table $table): Table
    {
        $writable = fn (): bool => Gate::allows('settings.write');

        return $table
            ->defaultSort('created_at')
            ->columns([
                TextColumn::make('name')->placeholder(__('Unnamed'))->searchable(),
                IconColumn::make('default_flag')->label('Default')->boolean(),
                IconColumn::make('active')->boolean(),
                TextColumn::make('features')->label('Enabled features')
                    ->state(fn (BillingPortalConfiguration $r) => collect($r->features)->filter(fn ($f) => $f['enabled'] ?? false)->keys()
                        ->map(fn (string $k) => Locale::value($k, true))->implode(', ') ?: __('None'))
                    ->wrap(),
                TextColumn::make('id')->label('ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('edit')->icon(Heroicon::OutlinedPencilSquare)->visible($writable)
                    ->slideOver()->modalWidth('3xl')
                    ->schema(static::formFields())
                    ->fillForm(fn (BillingPortalConfiguration $r) => static::formState($r))
                    ->action(function (BillingPortalConfiguration $record, array $data, Action $action): void {
                        ServiceCall::run($action, fn () => static::save($record, $data), 'Configuration saved');
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePortalConfigurations::route('/')];
    }
}
