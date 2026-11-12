<?php

namespace App\Filament\Resources\PromotionCodes;

use App\Billing\Services\PromotionCodeService;
use App\Billing\Support\Locale;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Coupons\CouponResource;
use App\Filament\Resources\PromotionCodes\Pages\ManagePromotionCodes;
use App\Filament\Support\Currencies;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\PromotionCode;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class PromotionCodeResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = PromotionCode::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 61;

    protected static ?string $navigationParentItem = CouponResource::class;

    protected static ?string $navigationLabel = 'Promotion codes';

    protected static ?string $recordTitleAttribute = 'code';

    /** @return list<mixed> */
    public static function createForm(bool $withCoupon = true): array
    {
        $fields = [];

        if ($withCoupon) {
            $fields[] = Select::make('coupon')->required()->searchable()->columnSpanFull()
                ->options(fn () => Coupon::query()->latest()->get()->filter->isRedeemable()
                    ->mapWithKeys(fn (Coupon $c) => [$c->public_id => trim(($c->name ?? '').' ('.$c->public_id.') - '.CouponResource::discountLabel($c))])->all());
        }

        return [
            ...$fields,
            TextInput::make('code')->maxLength(500)->regex('/^[A-Za-z0-9-]+$/')
                ->helperText(__('Customer-facing code. Generated when empty.')),
            Select::make('customer')->label('Restrict to customer')->searchable()
                ->getSearchResultsUsing(fn (string $search) => Customer::query()
                    ->where(fn (Builder $q) => $q->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%"))
                    ->limit(50)->get()->mapWithKeys(fn (Customer $c) => [$c->id => ($c->email ?? $c->name ?? $c->id)])->all())
                ->getOptionLabelUsing(fn ($value) => ($c = Customer::find($value))?->email ?? $c?->name ?? $value),
            DateTimePicker::make('expires_at')->minDate(now()),
            TextInput::make('max_redemptions')->numeric()->integer()->minValue(1),
            Toggle::make('first_time_transaction')->label('First-time customers only')->inline(false),
            TextInput::make('minimum_amount')->numeric()->minValue(0.01)->helperText(__('Minimum first invoice subtotal.')),
            Select::make('minimum_amount_currency')->label('Minimum amount currency')->options(Currencies::options())
                ->default(Currencies::default())->searchable(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function createPayload(array $data): array
    {
        $currency = strtolower($data['minimum_amount_currency'] ?? Currencies::default());
        $minimum = Currencies::toMinor($data['minimum_amount'] ?? null, $currency);

        $restrictions = array_filter([
            'first_time_transaction' => ! empty($data['first_time_transaction']) ? true : null,
            'minimum_amount' => $minimum,
            'minimum_amount_currency' => $minimum !== null ? $currency : null,
        ], fn ($v) => $v !== null);

        return array_filter([
            'coupon' => $data['coupon'],
            'code' => ($data['code'] ?? '') === '' ? null : $data['code'],
            'customer' => $data['customer'] ?? null,
            'expires_at' => ! empty($data['expires_at']) ? CarbonImmutable::parse($data['expires_at'])->getTimestamp() : null,
            'max_redemptions' => $data['max_redemptions'] ?? null,
            'restrictions' => $restrictions ?: null,
        ], fn ($v) => $v !== null);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['coupon', 'customer']))
            ->columns([
                TextColumn::make('code')->searchable()->copyable()->fontFamily('mono'),
                TextColumn::make('coupon')->state(fn (PromotionCode $p) => ($p->coupon->name ?? $p->coupon->public_id).' - '.CouponResource::discountLabel($p->coupon)),
                TextColumn::make('customer')->state(fn (PromotionCode $p) => $p->customer ? ($p->customer->email ?? $p->customer->id) : __('Any customer')),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->state(fn (PromotionCode $p) => $p->isActive() ? 'Active' : 'Inactive')
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
                TextColumn::make('redemptions')->state(fn (PromotionCode $p) => Locale::digits($p->times_redeemed).' / '.(isset($p->max_redemptions) ? Locale::digits($p->max_redemptions) : __('unlimited'))),
                TextColumn::make('expires_at')->localDateTime()->placeholder('-'),
                TextColumn::make('restrictions')->state(fn (PromotionCode $p) => collect([
                    $p->first_time_transaction ? __('First-time only') : null,
                    $p->minimum_amount !== null ? __('Min :amount', ['amount' => Currencies::format($p->minimum_amount, $p->minimum_amount_currency)]) : null,
                ])->filter()->implode(', ') ?: null)->placeholder('-'),
                TextColumn::make('created_at')->localDateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('active')->trueLabel(__('Active'))->falseLabel(__('Inactive'))
                    ->queries(
                        true: fn (Builder $q) => $q->active(),
                        false: fn (Builder $q) => $q->active(false),
                        blank: fn (Builder $q) => $q,
                    ),
            ])
            ->recordActions([
                Action::make('deactivate')->icon('heroicon-o-pause-circle')->color('gray')->requiresConfirmation()
                    ->visible(fn (PromotionCode $record) => Gate::allows('billing.write') && $record->active_flag)
                    ->action(fn (PromotionCode $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(PromotionCodeService::class)->update($record, ['active' => false]), 'Promotion code deactivated',
                    )),
                Action::make('activate')->icon('heroicon-o-play-circle')->color('gray')
                    ->visible(fn (PromotionCode $record) => Gate::allows('billing.write') && ! $record->active_flag && $record->isUsable())
                    ->action(fn (PromotionCode $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(PromotionCodeService::class)->update($record, ['active' => true]), 'Promotion code activated',
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePromotionCodes::route('/')];
    }
}
