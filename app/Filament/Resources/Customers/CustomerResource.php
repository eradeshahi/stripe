<?php

namespace App\Filament\Resources\Customers;

use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\BalanceTransactionsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\EntitlementsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\CreditGrantsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\Customers\RelationManagers\PaymentMethodsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Support\Currencies;
use App\Filament\Support\NavGroups;
use App\Models\Customer;
use App\Models\Discount;
use BackedEnum;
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
    use AuthorizesByRole;

    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::CUSTOMERS;

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'email', 'id', 'external_id'];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->searchPlaceholder('Search name, email, id or email:"a@b.com"')
            ->columns([
                TextColumn::make('name')->placeholder('-')->searchable(),
                TextColumn::make('email')->placeholder('-')->searchable()->copyable(),
                TextColumn::make('id')->label('ID')->searchable()->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('external_id')->label('External ID')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('balance')->state(fn (Customer $c) => Currencies::format($c->balance, $c->currency ?? Currencies::default()))
                    ->color(fn (Customer $c) => $c->balance < 0 ? 'success' : ($c->balance > 0 ? 'warning' : null))
                    ->alignEnd(),
                IconColumn::make('delinquent')->boolean()->trueColor('danger')->falseIcon(''),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->filters([
                TernaryFilter::make('delinquent')->label('Delinquent'),
                TernaryFilter::make('has_balance')->label('Balance')
                    ->trueLabel('Has a balance')->falseLabel('No balance')
                    ->queries(
                        true: fn (Builder $q) => $q->where('balance', '!=', 0),
                        false: fn (Builder $q) => $q->where('balance', 0),
                        blank: fn (Builder $q) => $q,
                    ),
            ])
            ->recordUrl(fn (Customer $c) => static::getUrl('view', ['record' => $c]));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Details')->columns(3)->schema([
                TextEntry::make('name')->placeholder('-'),
                TextEntry::make('email')->placeholder('-')->copyable(),
                TextEntry::make('phone')->placeholder('-'),
                TextEntry::make('id')->label('ID')->copyable(),
                TextEntry::make('external_id')->label('External ID')->placeholder('-'),
                TextEntry::make('created_at')->dateTime(),
                TextEntry::make('address')->state(fn (Customer $c) => collect($c->address ?? [])->filter()->implode(', ') ?: null)->placeholder('-'),
                TextEntry::make('tax_exempt')->badge(),
                TextEntry::make('description')->placeholder('-'),
            ]),
            Section::make('Billing')->columns(3)->schema([
                TextEntry::make('balance')
                    ->state(fn (Customer $c) => Currencies::format($c->balance, $c->currency ?? Currencies::default()))
                    ->helperText(fn (Customer $c) => $c->balance < 0 ? 'Credit applied to the next invoice' : ($c->balance > 0 ? 'Added to the next invoice' : null)),
                TextEntry::make('invoice_prefix'),
                TextEntry::make('standing')->badge()->state(fn (Customer $c) => $c->delinquent ? 'Delinquent' : 'In good standing')
                    ->color(fn (string $state) => $state === 'Delinquent' ? 'danger' : 'success'),
                TextEntry::make('discount')->columnSpanFull()
                    ->state(fn (Customer $c) => static::discountLabel($c))->placeholder('No active discount'),
            ]),
        ]);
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
            ? rtrim(rtrim(number_format($coupon->percent_off, 2), '0'), '.').'% off'
            : Currencies::format($coupon->amount_off, $coupon->currency).' off';

        return collect([
            $coupon->name ?? $coupon->public_id,
            $off,
            $coupon->duration->value.($coupon->duration_in_months ? " ({$coupon->duration_in_months} months)" : ''),
            $discount->promotionCode ? 'code '.$discount->promotionCode->code : null,
        ])->filter()->implode(' - ');
    }

    public static function getRelations(): array
    {
        return [
            SubscriptionsRelationManager::class,
            InvoicesRelationManager::class,
            PaymentMethodsRelationManager::class,
            BalanceTransactionsRelationManager::class,
            EntitlementsRelationManager::class,
            CreditGrantsRelationManager::class,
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
