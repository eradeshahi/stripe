<?php

namespace App\Filament\Resources\Customers;

use App\Billing\Services\CreditGrantService;
use App\Billing\Support\Locale;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\BalanceTransactionsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\CreditGrantsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\CreditNotesRelationManager;
use App\Filament\Resources\Customers\RelationManagers\EntitlementsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\Customers\RelationManagers\PaymentMethodsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\QuotesRelationManager;
use App\Filament\Resources\Customers\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\TestClocks\TestClockResource;
use App\Filament\Support\Currencies;
use App\Filament\Support\NavGroups;
use App\Models\Customer;
use App\Models\CustomerTaxId;
use App\Models\Discount;
use App\Models\PaymentMethod;
use BackedEnum;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class CustomerResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::CUSTOMERS;

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'email', 'id', 'external_id'];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->searchPlaceholder(__('Search name, email, id or email:"a@b.com"'))
            ->columns([
                TextColumn::make('name')->placeholder('-')->searchable(),
                TextColumn::make('email')->placeholder('-')->searchable()->copyable(),
                TextColumn::make('id')->label('ID')->searchable()->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('external_id')->label('External ID')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('balance')->state(fn (Customer $c) => Currencies::format($c->balance, $c->currency ?? Currencies::default()))
                    ->color(fn (Customer $c) => $c->balance < 0 ? 'success' : ($c->balance > 0 ? 'warning' : null))
                    ->alignEnd(),
                IconColumn::make('delinquent')->boolean()->trueColor('danger')->falseIcon(''),
                TextColumn::make('created_at')->localDateTime()->sortable(),
            ])
            ->filters([
                TernaryFilter::make('delinquent')->label('Delinquent'),
                TernaryFilter::make('has_balance')->label('Balance')
                    ->trueLabel(__('Has a balance'))->falseLabel(__('No balance'))
                    ->queries(
                        true: fn (Builder $q) => $q->where('balance', '!=', 0),
                        false: fn (Builder $q) => $q->where('balance', 0),
                        blank: fn (Builder $q) => $q,
                    ),
            ])
            ->recordUrl(fn (Customer $c) => static::getUrl('view', ['record' => $c]));
    }

    /** The details panel beside the customer's sections, in the order of Stripe's customer page. */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('Details'))->compact()->schema([
                TextEntry::make('id')->label('Customer ID')->copyable(),
                TextEntry::make('created_at')->label('Customer since')->localDateTime(),
                TextEntry::make('email')->placeholder('-')->copyable(),
                TextEntry::make('phone')->placeholder('-'),
                TextEntry::make('description')->placeholder('-'),
                TextEntry::make('business_name')->visible(fn (Customer $c) => filled($c->business_name)),
                TextEntry::make('individual_name')->visible(fn (Customer $c) => filled($c->individual_name)),
                TextEntry::make('external_id')->label('External ID')->visible(fn (Customer $c) => filled($c->external_id)),
                TextEntry::make('billing_address')->label('Billing address')->listWithLineBreaks()->placeholder('-')
                    ->state(fn (Customer $c) => static::addressLines($c->address)),
                TextEntry::make('shipping_address')->label('Shipping address')->listWithLineBreaks()->placeholder('-')
                    ->state(fn (Customer $c) => $c->shipping ? array_values(array_filter([
                        $c->shipping['name'] ?? null, $c->shipping['phone'] ?? null, ...static::addressLines($c->shipping['address'] ?? null),
                    ])) : null),
                TextEntry::make('preferred_locales')->label('Preferred locales')->badge()->color('gray')->placeholder('-'),
                TextEntry::make('currency')->formatStateUsing(fn ($state) => strtoupper($state))->placeholder(__('Not set')),
                TextEntry::make('testClock.name')->label('Test clock')->visible(fn (Customer $c) => $c->test_clock_id !== null)
                    ->state(fn (Customer $c) => $c->testClock?->name ?? $c->test_clock_id)
                    ->url(fn (Customer $c) => TestClockResource::getUrl('view', ['record' => $c->test_clock_id])),
            ]),
            Section::make(__('Balances'))->compact()->schema([
                TextEntry::make('balance')->label('Customer balance')
                    ->state(fn (Customer $c) => Currencies::format($c->balance, $c->currency ?? Currencies::default()))
                    ->helperText(fn (Customer $c) => $c->balance < 0 ? __('Credit applied to the next invoice') : ($c->balance > 0 ? __('Added to the next invoice') : null)),
                TextEntry::make('credit_balance')->label('Credit balance')->listWithLineBreaks()->placeholder(__('None'))
                    ->state(fn (Customer $c) => array_map(
                        fn (array $b) => Currencies::format($b['available'], $b['currency']),
                        app(CreditGrantService::class)->summary($c),
                    )),
                TextEntry::make('standing')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->state(fn (Customer $c) => $c->delinquent ? 'Delinquent' : 'In good standing')
                    ->color(fn (string $state) => $state === 'Delinquent' ? 'danger' : 'success'),
                TextEntry::make('discount')->state(fn (Customer $c) => static::discountLabel($c))->placeholder(__('No active discount')),
            ]),
            Section::make(__('Invoice settings'))->compact()->schema([
                TextEntry::make('default_payment_method')->label('Default payment method')->placeholder(__('None'))
                    ->state(fn (Customer $c) => ($id = $c->invoiceSettings()['default_payment_method'])
                        ? (PaymentMethod::query()->find($id)?->label() ?? $id)
                        : null),
                TextEntry::make('invoice_prefix'),
                TextEntry::make('next_invoice_sequence')->label('Next invoice sequence')->formatStateUsing(fn ($state) => Locale::digits($state)),
                TextEntry::make('invoice_footer')->label('Invoice footer')->placeholder('-')
                    ->state(fn (Customer $c) => $c->invoiceSettings()['footer']),
                TextEntry::make('custom_fields')->label('Custom fields')->listWithLineBreaks()->placeholder('-')
                    ->state(fn (Customer $c) => array_map(fn (array $f) => $f['name'].': '.$f['value'], $c->invoiceSettings()['custom_fields'] ?? [])),
            ]),
            Section::make(__('Tax'))->compact()->schema([
                TextEntry::make('tax_exempt')->label('Tax status')->badge()->formatStateUsing(fn ($state) => Locale::value($state)),
                TextEntry::make('tax_ids')->label('Tax IDs')->listWithLineBreaks()->placeholder(__('None'))
                    ->state(fn (Customer $c) => $c->taxIds->map(fn (CustomerTaxId $t) => Locale::value($t->type).': '.$t->value)->all()),
            ]),
            Section::make(__('Metadata'))->compact()->schema([
                KeyValueEntry::make('metadata')->hiddenLabel()->placeholder(__('No metadata'))
                    ->keyLabel(__('Key'))->valueLabel(__('Value')),
            ]),
        ]);
    }

    /** @return list<string> */
    public static function addressLines(?array $address): array
    {
        if (! $address) {
            return [];
        }

        $country = $address['country'] ?? null;

        return array_values(array_filter([
            $address['line1'] ?? null,
            $address['line2'] ?? null,
            trim(implode(' ', array_filter([$address['city'] ?? null, $address['state'] ?? null, $address['postal_code'] ?? null]))),
            $country && class_exists(\Locale::class) ? (\Locale::getDisplayRegion('-'.$country, app()->getLocale()) ?: $country) : $country,
        ]));
    }

    public static function activeDiscount(Customer $customer): ?Discount
    {
        return Discount::query()->customerLevel()->activeAt(now())
            ->where('customer_id', $customer->id)->with(['coupon', 'promotionCode'])->latest('start')->first();
    }

    public static function discountLabel(Customer $customer): ?string
    {
        $discount = static::activeDiscount($customer);

        if (! $discount) {
            return null;
        }

        $coupon = $discount->coupon;
        $off = $coupon->percent_off !== null
            ? __(':amount% off', ['amount' => Locale::digits(rtrim(rtrim(number_format($coupon->percent_off, 2), '0'), '.'))])
            : __(':amount off', ['amount' => Currencies::format($coupon->amount_off, $coupon->currency)]);

        return collect([
            $coupon->name ?? $coupon->public_id,
            $off,
            Locale::value($coupon->duration).($coupon->duration_in_months ? ' ('.__(':count months', ['count' => $coupon->duration_in_months]).')' : ''),
            $discount->promotionCode ? __('code :code', ['code' => $discount->promotionCode->code]) : null,
        ])->filter()->implode(' - ');
    }

    /** In page order; ViewCustomer stacks them like the sections of Stripe's customer page. */
    public static function getRelations(): array
    {
        return [
            SubscriptionsRelationManager::class,
            PaymentsRelationManager::class,
            PaymentMethodsRelationManager::class,
            InvoicesRelationManager::class,
            QuotesRelationManager::class,
            CreditNotesRelationManager::class,
            BalanceTransactionsRelationManager::class,
            CreditGrantsRelationManager::class,
            EntitlementsRelationManager::class,
            EventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'view' => ViewCustomer::route('/{record}'),
        ];
    }
}
