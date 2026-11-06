<?php

namespace App\Filament\Resources\Subscriptions;

use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Support\Currencies;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Price;
use App\Models\PromotionCode;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/** Fields and payload mapping of the "create subscription" form shared by the list page and the customer screen. */
final class SubscriptionForm
{
    /** @param  ?Customer  $customer  fixed customer (customer screen) or null to pick one in the form */
    public static function action(?Customer $customer = null): Action
    {
        return Action::make('createSubscription')->label('Create subscription')->icon(Heroicon::OutlinedPlus)
            ->visible(fn () => Gate::allows('billing.write'))
            ->modalHeading(__('Create subscription'))->modalWidth('3xl')
            ->schema(self::schema($customer))
            ->action(function (array $data, Action $action) use ($customer): void {
                $target = $customer ?? Customer::query()->findOrFail($data['customer']);
                [$items, $options] = self::payload($data);
                $subscription = app(SubscriptionOperator::class)->create($target, $items, $options);

                if (! $subscription) {
                    $action->halt();
                }

                $action->redirect(SubscriptionResource::getUrl('view', ['record' => $subscription]));
            });
    }

    /** @return list<mixed> */
    public static function schema(?Customer $customer = null): array
    {
        return [
            Select::make('customer')->label('Customer')->required()->searchable()->visible($customer === null)
                ->getSearchResultsUsing(fn (string $search) => Customer::query()
                    ->where(fn (Builder $q) => $q->whereLike('email', "%{$search}%")->orWhereLike('name', "%{$search}%"))
                    ->limit(50)->get()->mapWithKeys(fn (Customer $c) => [$c->id => trim(($c->name ?? '').' '.($c->email ?? '')) ?: $c->id])->all())
                ->getOptionLabelUsing(fn ($value) => ($c = Customer::query()->find($value)) ? (trim(($c->name ?? '').' '.($c->email ?? '')) ?: $c->id) : $value),
            Repeater::make('items')->required()->minItems(1)->maxItems(20)->defaultItems(1)->addActionLabel(__('Add item'))->columns(2)
                ->schema([
                    Select::make('price')->label('Price')->required()->searchable()->live()
                        ->options(fn () => self::priceOptions($customer)),
                    TextInput::make('quantity')->integer()->minValue(1)->default(1)->required()
                        ->visible(fn (Get $get) => ! self::isMetered($get('price'))),
                ]),
            Select::make('collection_method')->required()->live()->default('charge_automatically')
                ->options(['charge_automatically' => __('Charge automatically (merchant collects)'), 'send_invoice' => __('Send invoice')]),
            TextInput::make('days_until_due')->integer()->minValue(1)->maxValue(365)->default((int) config('billing.default_days_until_due', 30))
                ->visible(fn (Get $get) => $get('collection_method') === 'send_invoice'),
            Select::make('payment_behavior')->required()->default('default_incomplete')
                ->options(['default_incomplete' => __('Default incomplete (active after the first invoice is paid)'), 'allow_incomplete' => __('Allow incomplete (active immediately)')])
                ->visible(fn (Get $get) => $get('collection_method') === 'charge_automatically'),
            Select::make('trial')->label('Trial')->live()->default('none')
                ->options(['none' => __('No trial'), 'days' => __('Trial period in days'), 'end' => __('Trial until a date')]),
            TextInput::make('trial_period_days')->integer()->minValue(1)->maxValue(730)->required()
                ->visible(fn (Get $get) => $get('trial') === 'days'),
            DateTimePicker::make('trial_end')->required()->minDate(now()->addMinute())->maxDate(now()->addYears(2))
                ->visible(fn (Get $get) => $get('trial') === 'end'),
            Select::make('discount')->label('Coupon or promotion code')->searchable()->placeholder(__('None'))
                ->options(fn () => self::discountOptions()),
            ...self::thresholdFields(),
            KeyValue::make('metadata')->keyLabel(__('Key'))->valueLabel(__('Value')),
        ];
    }

    /** @return list<mixed> */
    public static function thresholdFields(): array
    {
        return [
            TextInput::make('billing_threshold_amount')->label('Billing threshold')->numeric()->minValue(0.01)->live(onBlur: true)
                ->helperText(__('Invoice metered usage mid-period once it reaches this amount, in major units of the price currency. Leave empty for none.')),
            Toggle::make('billing_threshold_reset')->label('Restart the billing period when the threshold is reached')
                ->visible(fn (Get $get) => filled($get('billing_threshold_amount'))),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    public static function payload(array $data): array
    {
        $prices = Price::query()->whereIn('id', array_column($data['items'], 'price'))->get()->keyBy('id');
        $items = array_map(function (array $row) use ($prices): array {
            $item = ['price' => $row['price']];

            if (! $prices->get($row['price'])?->isMetered()) {
                $item['quantity'] = (int) ($row['quantity'] ?? 1);
            }

            return $item;
        }, array_values($data['items']));

        $options = ['collection_method' => $data['collection_method']];

        if ($data['collection_method'] === 'send_invoice') {
            $options['days_until_due'] = (int) ($data['days_until_due'] ?? config('billing.default_days_until_due', 30));
        } else {
            $options['payment_behavior'] = $data['payment_behavior'] ?? 'default_incomplete';
        }

        match ($data['trial'] ?? 'none') {
            'days' => $options['trial_period_days'] = (int) $data['trial_period_days'],
            'end' => $options['trial_end'] = CarbonImmutable::parse($data['trial_end'])->getTimestamp(),
            default => null,
        };

        if (filled($data['discount'] ?? null)) {
            [$kind, $id] = explode(':', $data['discount'], 2);
            $options[$kind] = $id;
        }

        if (filled($data['billing_threshold_amount'] ?? null)) {
            $minor = Currencies::toMinor($data['billing_threshold_amount'], $prices->first()?->currency ?? Currencies::default());

            if ($minor !== null && $minor > 0) {
                $options['billing_thresholds'] = ['amount_gte' => $minor, 'reset_billing_cycle_anchor' => (bool) ($data['billing_threshold_reset'] ?? false)];
            }
        }

        $metadata = array_filter((array) ($data['metadata'] ?? []), fn ($v) => filled($v));

        if ($metadata) {
            $options['metadata'] = $metadata;
        }

        return [$items, $options];
    }

    /** @return array<string, string> */
    public static function priceOptions(?Customer $customer = null): array
    {
        return Price::query()->with('product')->where('active', true)->where('type', 'recurring')
            ->when($customer?->currency, fn (Builder $q, string $currency) => $q->where('currency', $currency))
            ->limit(200)->get()
            ->mapWithKeys(fn (Price $p) => [$p->id => self::priceLabel($p)])->all();
    }

    public static function priceLabel(Price $price): string
    {
        $amount = $price->isMetered() ? __('metered') : Money::format($price->unit_amount, $price->currency);

        return trim("{$price->product->name} {$price->nickname}").' - '.$amount.' / '.Locale::value($price->recurring_interval);
    }

    private static function isMetered(?string $priceId): bool
    {
        return $priceId && (bool) Price::query()->find($priceId)?->isMetered();
    }

    /** @return array<string, array<string, string>> */
    public static function discountOptions(): array
    {
        $coupons = Coupon::query()->where('valid', true)->limit(100)->get()
            ->mapWithKeys(fn (Coupon $c) => ["coupon:{$c->public_id}" => $c->name ?: $c->public_id])->all();
        $codes = PromotionCode::query()->active()->with('coupon')->limit(100)->get()
            ->mapWithKeys(fn (PromotionCode $p) => ["promotion_code:{$p->id}" => $p->code])->all();

        return array_filter([__('Coupons') => $coupons, __('Promotion codes') => $codes]);
    }
}
