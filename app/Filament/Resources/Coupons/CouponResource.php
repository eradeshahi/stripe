<?php

namespace App\Filament\Resources\Coupons;

use App\Billing\Enums\CouponDuration;
use App\Billing\Services\CouponService;
use App\Billing\Services\PromotionCodeService;
use App\Billing\Support\Locale;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Coupons\Pages\ManageCoupons;
use App\Filament\Resources\PromotionCodes\PromotionCodeResource;
use App\Filament\Support\Currencies;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Http\Rules\Metadata;
use App\Models\Coupon;
use App\Models\Product;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class CouponResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = Coupon::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 60;

    protected static ?string $recordTitleAttribute = 'name';

    /** @return list<mixed> */
    public static function createForm(): array
    {
        $percent = fn (Get $get) => $get('kind') !== 'amount';
        $repeating = fn (Get $get) => $get('duration') === CouponDuration::Repeating->value;

        return [
            TextInput::make('id')->label('Coupon code / ID')->maxLength(40)->regex('/^[A-Za-z0-9_.\-]+$/')
                ->helperText(__('Optional. Generated when empty.')),
            TextInput::make('name')->maxLength(40),
            Radio::make('kind')->options(['percent' => __('Percentage discount'), 'amount' => __('Fixed amount discount')])
                ->default('percent')->required()->live()->inline(),
            TextInput::make('percent_off')->label('Percent off')->numeric()->minValue(0.01)->maxValue(100)->required()->visible($percent),
            TextInput::make('amount_off')->label('Amount off')->numeric()->minValue(0.01)->required()->visible(fn (Get $get) => ! $percent($get)),
            Select::make('currency')->options(Currencies::options())->default(Currencies::default())->searchable()->required()
                ->visible(fn (Get $get) => ! $percent($get)),
            Select::make('duration')->options(['once' => __('Once'), 'repeating' => __('Multiple months'), 'forever' => __('Forever')])
                ->default('once')->required()->live(),
            TextInput::make('duration_in_months')->numeric()->integer()->minValue(1)->maxValue(1200)->required()->visible($repeating),
            TextInput::make('max_redemptions')->numeric()->integer()->minValue(1),
            DateTimePicker::make('redeem_by')->label('Redeem by')->minDate(now()),
            Select::make('products')->label('Limit to products')->multiple()->searchable()
                ->options(fn () => Product::query()->orderBy('name')->pluck('name', 'id')->all())
                ->helperText(__('Empty means it applies to everything.'))->columnSpanFull(),
            KeyValue::make('metadata')->rule(new Metadata(keyValueRows: true))->columnSpanFull(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function createPayload(array $data): array
    {
        $amount = ($data['kind'] ?? 'percent') === 'amount';
        $currency = strtolower($data['currency'] ?? Currencies::default());

        $input = [
            'id' => $data['id'] ?? null,
            'name' => $data['name'] ?? null,
            'percent_off' => $amount ? null : $data['percent_off'],
            'amount_off' => $amount ? Currencies::toMinor($data['amount_off'], $currency) : null,
            'currency' => $amount ? $currency : null,
            'duration' => $data['duration'],
            'duration_in_months' => $data['duration'] === 'repeating' ? (int) $data['duration_in_months'] : null,
            'max_redemptions' => $data['max_redemptions'] ?? null,
            'redeem_by' => ! empty($data['redeem_by']) ? CarbonImmutable::parse($data['redeem_by'])->getTimestamp() : null,
            'applies_to' => ! empty($data['products']) ? ['products' => array_values($data['products'])] : null,
            'metadata' => ! empty($data['metadata']) ? $data['metadata'] : null,
        ];

        return array_filter($input, fn ($v) => $v !== null && $v !== '');
    }

    public static function discountLabel(Coupon $coupon): string
    {
        return $coupon->percent_off !== null
            ? __(':amount% off', ['amount' => Locale::digits(rtrim(rtrim(number_format($coupon->percent_off, 2), '0'), '.'))])
            : __(':amount off', ['amount' => Currencies::format($coupon->amount_off, $coupon->currency)]);
    }

    public static function status(Coupon $coupon): string
    {
        return match (true) {
            $coupon->isExpired() => 'Expired',
            $coupon->isExhausted() => 'Redeemed out',
            default => 'Valid',
        };
    }

    /** @return list<Action> */
    public static function recordActions(): array
    {
        $write = fn () => Gate::allows('billing.write');

        return [
            Action::make('edit')->icon('heroicon-o-pencil-square')->visible($write)
                ->modalHeading(__('Edit coupon'))
                ->modalDescription(__('The discount itself is immutable. Create a new coupon to change it.'))
                ->schema([
                    TextInput::make('name')->maxLength(40),
                    KeyValue::make('metadata')->rule(new Metadata(keyValueRows: true)),
                ])
                ->fillForm(fn (Coupon $record) => ['name' => $record->name, 'metadata' => $record->metadata ?? []])
                ->action(function (array $data, Coupon $record, Action $action): void {
                    $metadata = array_replace(array_fill_keys(array_keys($record->metadata ?? []), ''), $data['metadata'] ?? []);

                    ServiceCall::run($action, fn () => app(CouponService::class)->update($record, [
                        'name' => ($data['name'] ?? '') === '' ? null : $data['name'],
                        'metadata' => $metadata,
                    ]), 'Coupon updated');
                }),

            Action::make('createPromotionCode')->label('Create promotion code')->icon('heroicon-o-ticket')->color('gray')
                ->visible(fn (Coupon $record) => Gate::allows('billing.write') && $record->isRedeemable())
                ->modalHeading(__('Create promotion code'))->modalWidth('3xl')
                ->schema([Grid::make(2)->schema(PromotionCodeResource::createForm(withCoupon: false))])
                ->action(fn (array $data, Coupon $record, Action $action) => ServiceCall::run(
                    $action,
                    fn () => app(PromotionCodeService::class)->create(PromotionCodeResource::createPayload($data + ['coupon' => $record->public_id])),
                    'Promotion code created',
                )),

            Action::make('delete')->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()
                ->modalDescription(__('Existing discounts keep applying, but no new redemptions are possible and its promotion codes stop working.'))
                ->visible($write)
                ->action(fn (Coupon $record, Action $action) => ServiceCall::run($action, fn () => app(CouponService::class)->delete($record), 'Coupon deleted')),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->placeholder('-')->searchable(),
                TextColumn::make('public_id')->label('ID')->searchable()->copyable(),
                TextColumn::make('discount')->state(fn (Coupon $c) => static::discountLabel($c)),
                TextColumn::make('duration')->state(fn (Coupon $c) => Locale::value($c->duration).($c->duration_in_months ? ' ('.__(':count mo', ['count' => $c->duration_in_months]).')' : '')),
                TextColumn::make('redemptions')->state(fn (Coupon $c) => Locale::digits($c->times_redeemed).' / '.(isset($c->max_redemptions) ? Locale::digits($c->max_redemptions) : __('unlimited'))),
                TextColumn::make('redeem_by')->localDateTime()->placeholder('-'),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->state(fn (Coupon $c) => static::status($c))
                    ->color(fn (string $state) => $state === 'Valid' ? 'success' : 'gray'),
            ])
            ->recordActions(static::recordActions());
    }

    public static function getPages(): array
    {
        return ['index' => ManageCoupons::route('/')];
    }
}
