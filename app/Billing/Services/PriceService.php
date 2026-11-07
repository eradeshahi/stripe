<?php

namespace App\Billing\Services;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Patch;
use App\Http\Resources\PriceResource;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\BillingMeter;
use App\Models\Price;
use App\Models\Product;
use App\Models\SubscriptionItem;
use App\Models\SubscriptionSchedule;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Also the entry point for inline price_data (subscription items, invoice items): call create() with
 * $active = false so throwaway prices stay out of the catalog.
 */
class PriceService
{
    private const MAX_INTERVAL_COUNT = ['day' => 1095, 'week' => 156, 'month' => 36, 'year' => 3];

    private const DECIMAL = '/^\d{1,12}(\.\d{1,12})?$/';

    public function __construct(private readonly EventRecorder $events) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input, bool $active = true): Price
    {
        $data = Validator::make($input, $this->createRules())->validate();

        $scheme = $data['billing_scheme'] ?? (isset($data['tiers']) ? 'tiered' : 'per_unit');
        $product = $data['product'] ?? null;
        $productData = $input['product_data'] ?? null;

        if (($product === null) === ($productData === null)) {
            throw BillingException::invalid('You must provide exactly one of product or product_data.', 'product');
        }

        $attributes = $scheme === 'tiered' ? $this->tieredAttributes($data) : $this->perUnitAttributes($data);
        $attributes += $this->recurringAttributes($data['recurring'] ?? null);
        $attributes['currency_options'] = $this->currencyOptions($data['currency_options'] ?? [], strtolower($data['currency']), $scheme) ?: null;

        return DB::transaction(function () use ($data, $attributes, $scheme, $product, $productData, $active): Price {
            $product ??= app(ProductService::class)->create($productData)->id;

            $this->claimLookupKey($data['lookup_key'] ?? null, (bool) ($data['transfer_lookup_key'] ?? false));

            $price = Price::create($attributes + [
                'product_id' => $product,
                'currency' => strtolower($data['currency']),
                'billing_scheme' => $scheme,
                'lookup_key' => $data['lookup_key'] ?? null,
                'nickname' => $data['nickname'] ?? null,
                'tax_behavior' => $data['tax_behavior'] ?? 'unspecified',
                'active' => $data['active'] ?? $active,
                'metadata' => Patch::metadata(null, $data['metadata'] ?? []),
            ]);

            $this->events->record('price.created', $price);

            return $price;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(Price $price, array $input): Price
    {
        $data = Validator::make($input, [
            'active' => ['boolean'],
            'metadata' => ['nullable', new Metadata],
            'nickname' => ['nullable', 'string', 'max:250'],
            'lookup_key' => ['nullable', 'string', 'max:200'],
            'transfer_lookup_key' => ['boolean'],
            'tax_behavior' => ['nullable', Rule::in(['inclusive', 'exclusive', 'unspecified'])],
            'currency_options' => ['nullable', 'array', 'max:50'],
        ] + $this->optionRules())->validate();

        return DB::transaction(function () use ($price, $data): Price {
            $before = (new PriceResource($price))->resolve();
            $previousOptions = $price->currency_options;

            if (array_key_exists('metadata', $data)) {
                $price->metadata = Patch::metadata($price->metadata, $data['metadata']);
            }

            if (array_key_exists('nickname', $data)) {
                $price->nickname = $data['nickname'];
            }

            if (array_key_exists('active', $data)) {
                if (! $data['active'] && Product::query()->where('default_price_id', $price->id)->exists()) {
                    throw BillingException::invalid('This price is the default price of its product and cannot be archived. Set another default_price first.', 'active');
                }

                $price->active = $data['active'];
            }

            if (array_key_exists('lookup_key', $data) && $data['lookup_key'] !== $price->lookup_key) {
                $this->claimLookupKey($data['lookup_key'], (bool) ($data['transfer_lookup_key'] ?? false), $price);
                $price->lookup_key = $data['lookup_key'];
            }

            if (isset($data['tax_behavior']) && $data['tax_behavior'] !== ($price->tax_behavior ?? 'unspecified')) {
                if (($price->tax_behavior ?? 'unspecified') !== 'unspecified' || $data['tax_behavior'] === 'unspecified') {
                    throw BillingException::invalid('The tax behavior of a price cannot be changed once it is set to inclusive or exclusive.', 'tax_behavior');
                }

                $price->tax_behavior = $data['tax_behavior'];
            }

            if (array_key_exists('currency_options', $data)) {
                $price->currency_options = $this->mergeCurrencyOptions($price, (array) $data['currency_options']);
            }

            if ($price->isDirty()) {
                $changedOptions = $price->isDirty('currency_options');
                $price->save();
                $previous = Patch::previous($before, (new PriceResource($price))->resolve());
                $changedOptions && $previous['currency_options'] = $previousOptions ?? (object) [];
                $this->events->record('price.updated', $price, $previous);
            }

            return $price;
        });
    }

    private function claimLookupKey(?string $key, bool $transfer, ?Price $except = null): void
    {
        if ($key === null) {
            return;
        }

        $holder = Price::query()->where('lookup_key', $key)->when($except, fn ($q) => $q->whereKeyNot($except->id))->first();

        if (! $holder) {
            return;
        }

        if (! $transfer) {
            throw BillingException::invalid('A price with this lookup key already exists. Pass transfer_lookup_key=true to move the key to this price.', 'lookup_key');
        }

        $holder->update(['lookup_key' => null]);
        $this->events->record('price.updated', $holder, ['lookup_key' => $key]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function perUnitAttributes(array $data): array
    {
        foreach (['tiers', 'tiers_mode'] as $field) {
            if (isset($data[$field])) {
                throw BillingException::invalid(':field can only be used with billing_scheme=tiered.', $field, replace: ['field' => $field]);
            }
        }

        $hasInt = isset($data['unit_amount']);
        $hasDecimal = isset($data['unit_amount_decimal']);

        if ($hasInt === $hasDecimal) {
            throw BillingException::invalid('Specify exactly one of unit_amount or unit_amount_decimal for a per_unit price.', 'unit_amount');
        }

        [$int, $decimal] = $this->amounts($data['unit_amount'] ?? null, $data['unit_amount_decimal'] ?? null);

        return [
            'unit_amount' => $int,
            'unit_amount_decimal' => $decimal,
            'transform_quantity' => isset($data['transform_quantity'])
                ? ['divide_by' => (int) $data['transform_quantity']['divide_by'], 'round' => $data['transform_quantity']['round']]
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function tieredAttributes(array $data): array
    {
        foreach (['unit_amount', 'unit_amount_decimal', 'transform_quantity'] as $field) {
            if (isset($data[$field])) {
                throw BillingException::invalid(':field cannot be used with billing_scheme=tiered.', $field, replace: ['field' => $field]);
            }
        }

        if (empty($data['tiers']) || empty($data['tiers_mode'])) {
            throw BillingException::invalid('A tiered price requires both tiers and tiers_mode.', 'tiers');
        }

        $normalized = $this->normalizeTiers($data['tiers'], 'tiers');

        return ['unit_amount' => null, 'unit_amount_decimal' => null, 'tiers' => $normalized, 'tiers_mode' => $data['tiers_mode'], 'transform_quantity' => null];
    }

    /**
     * @param  list<array<string, mixed>>  $tiers
     * @return list<array<string, mixed>>
     */
    private function normalizeTiers(array $tiers, string $param): array
    {
        $tiers = array_values($tiers);
        $previous = 0;
        $normalized = [];

        foreach ($tiers as $index => $tier) {
            $last = $index === array_key_last($tiers);
            $upTo = $tier['up_to'];

            if (($upTo === 'inf') !== $last) {
                throw BillingException::invalid($last ? 'The last tier must have up_to set to "inf".' : 'Only the last tier may have up_to set to "inf".', "{$param}[{$index}][up_to]");
            }

            if (! $last && (int) $upTo <= $previous) {
                throw BillingException::invalid('Tier up_to values must be strictly ascending.', "{$param}[{$index}][up_to]");
            }

            foreach ([['unit_amount', 'unit_amount_decimal'], ['flat_amount', 'flat_amount_decimal']] as [$int, $decimal]) {
                if (isset($tier[$int]) && isset($tier[$decimal])) {
                    throw BillingException::invalid('Specify only one of :int or :decimal per tier.', "{$param}[{$index}][{$int}]", replace: ['int' => $int, 'decimal' => $decimal]);
                }
            }

            if (collect(['unit_amount', 'unit_amount_decimal', 'flat_amount', 'flat_amount_decimal'])->every(fn ($k) => ! isset($tier[$k]))) {
                throw BillingException::invalid('Each tier needs a unit_amount or a flat_amount.', "{$param}[{$index}][unit_amount]");
            }

            [$unit, $unitDecimal] = $this->amounts($tier['unit_amount'] ?? null, $tier['unit_amount_decimal'] ?? null);
            [$flat, $flatDecimal] = $this->amounts($tier['flat_amount'] ?? null, $tier['flat_amount_decimal'] ?? null);

            $normalized[] = [
                'up_to' => $last ? 'inf' : (int) $upTo,
                'unit_amount' => $unit,
                'unit_amount_decimal' => $unitDecimal,
                'flat_amount' => $flat,
                'flat_amount_decimal' => $flatDecimal,
            ];
            $previous = $last ? $previous : (int) $upTo;
        }

        return $normalized;
    }

    /**
     * Normalized currency_options for a price in $default currency. Each option carries the amount shape of the
     * price's billing scheme (a per-unit amount, or tiers that share the price's tiers_mode) and a tax behavior.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, array<string, mixed>>
     */
    private function currencyOptions(array $options, string $default, string $scheme): array
    {
        $normalized = [];

        foreach ($options as $key => $option) {
            $currency = strtolower((string) $key);
            $param = "currency_options[{$currency}]";

            if (! preg_match('/^[a-z]{3}$/', $currency)) {
                throw BillingException::invalid('currency_options keys must be three-letter currency codes.', 'currency_options');
            }

            if ($currency === $default) {
                throw BillingException::invalid("currency_options cannot include the price's own currency (:default).", $param, replace: ['default' => $default]);
            }

            $option = (array) $option;

            if ($scheme === 'tiered') {
                if (isset($option['unit_amount']) || isset($option['unit_amount_decimal']) || empty($option['tiers'])) {
                    throw BillingException::invalid('A currency option of a tiered price takes tiers and no unit_amount.', "{$param}[tiers]");
                }

                $entry = ['tiers' => $this->normalizeTiers($option['tiers'], "{$param}[tiers]")];
            } else {
                if (isset($option['tiers']) || (isset($option['unit_amount']) === isset($option['unit_amount_decimal']))) {
                    throw BillingException::invalid('A currency option of a per_unit price takes exactly one of unit_amount or unit_amount_decimal.', "{$param}[unit_amount]");
                }

                [$int, $decimal] = $this->amounts($option['unit_amount'] ?? null, $option['unit_amount_decimal'] ?? null);
                $entry = ['unit_amount' => $int, 'unit_amount_decimal' => $decimal];
            }

            $normalized[$currency] = $entry + ['tax_behavior' => $option['tax_behavior'] ?? 'unspecified'];
        }

        return $normalized;
    }

    /**
     * An update adds or replaces the given currencies; an empty value removes one.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, array<string, mixed>>|null
     */
    private function mergeCurrencyOptions(Price $price, array $given): ?array
    {
        $current = $price->currency_options ?? [];
        $replace = [];

        foreach ($given as $currency => $option) {
            $currency = strtolower((string) $currency);

            if ($option === null || $option === '' || $option === []) {
                if (isset($current[$currency]) && $this->billsIn($price, $currency)) {
                    throw BillingException::invalid('The :currency option is used by subscriptions billed in :currency and cannot be removed.', "currency_options[{$currency}]", replace: ['currency' => $currency]);
                }

                unset($current[$currency]);

                continue;
            }

            $replace[$currency] = $option;
        }

        $merged = array_replace($current, $this->currencyOptions($replace, $price->currency, $price->billing_scheme ?? 'per_unit'));

        return $merged ?: null;
    }

    private function billsIn(Price $price, string $currency): bool
    {
        return SubscriptionItem::query()->where('price_id', $price->id)
            ->whereHas('subscription', fn ($q) => $q->where('currency', $currency)
                ->whereNotIn('status', [SubscriptionStatus::Canceled, SubscriptionStatus::IncompleteExpired]))
            ->exists() || $this->scheduledIn($price, $currency);
    }

    /** A schedule that has not finished still bills the price in its currency in its current or a future phase. */
    private function scheduledIn(Price $price, string $currency): bool
    {
        $schedules = SubscriptionSchedule::query()->where('currency', $currency)
            ->whereIn('status', [SubscriptionSchedule::NOT_STARTED, SubscriptionSchedule::ACTIVE])->get();

        foreach ($schedules as $schedule) {
            $phases = $schedule->phases()->where('position', '>=', $schedule->current_phase_position ?? 0)->get();

            foreach ($phases as $phase) {
                $used = array_merge(array_column($phase->items ?? [], 'price'), array_column($phase->add_invoice_items ?? [], 'price'));

                if (in_array($price->id, $used, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function optionRules(): array
    {
        $amount = ['nullable', 'integer', 'min:0', 'max:999999999999'];
        $decimal = ['nullable', 'regex:'.self::DECIMAL];

        return [
            'currency_options.*' => ['nullable', 'array'],
            'currency_options.*.unit_amount' => $amount,
            'currency_options.*.unit_amount_decimal' => $decimal,
            'currency_options.*.tax_behavior' => ['nullable', Rule::in(['inclusive', 'exclusive', 'unspecified'])],
            'currency_options.*.tiers' => ['nullable', 'array', 'min:1', 'max:250'],
            'currency_options.*.tiers.*.up_to' => ['required', $this->upToRule()],
            'currency_options.*.tiers.*.unit_amount' => $amount,
            'currency_options.*.tiers.*.unit_amount_decimal' => $decimal,
            'currency_options.*.tiers.*.flat_amount' => $amount,
            'currency_options.*.tiers.*.flat_amount_decimal' => $decimal,
        ];
    }

    private function upToRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== 'inf' && (! is_numeric($value) || (int) $value != $value || (int) $value < 1)) {
                $fail('Tier up_to must be a positive integer or "inf".');
            }
        };
    }

    /**
     * @param  array<string, mixed>|null  $recurring
     * @return array<string, mixed>
     */
    private function recurringAttributes(?array $recurring): array
    {
        if ($recurring === null) {
            return ['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'usage_type' => null, 'meter_id' => null, 'aggregate_usage' => null];
        }

        $interval = $recurring['interval'];
        $count = (int) ($recurring['interval_count'] ?? 1);
        $usage = $recurring['usage_type'] ?? 'licensed';

        if ($count > self::MAX_INTERVAL_COUNT[$interval]) {
            throw BillingException::invalid('The maximum billing period is three years.', 'recurring[interval_count]');
        }

        $meter = $recurring['meter'] ?? null;

        if ($meter !== null) {
            if ($usage !== 'metered') {
                throw BillingException::invalid('recurring[meter] requires usage_type=metered.', 'recurring[meter]');
            }

            if (! BillingMeter::query()->whereKey($meter)->first()?->isActive()) {
                throw BillingException::invalid('The meter specified is inactive.', 'recurring[meter]');
            }
        }

        $aggregate = $recurring['aggregate_usage'] ?? null;

        if ($aggregate !== null && $usage !== 'metered') {
            throw BillingException::invalid('recurring[aggregate_usage] requires usage_type=metered.', 'recurring[aggregate_usage]');
        }

        // A meter-backed price aggregates as its meter does (Stripe's current API).
        if ($aggregate !== null && $meter !== null) {
            throw BillingException::invalid('recurring[aggregate_usage] cannot be combined with recurring[meter]; the meter sets the aggregation.', 'recurring[aggregate_usage]');
        }

        return [
            'type' => 'recurring', 'recurring_interval' => $interval, 'recurring_interval_count' => $count, 'usage_type' => $usage, 'meter_id' => $meter,
            'aggregate_usage' => $usage === 'metered' && $meter === null ? ($aggregate ?? 'sum') : null,
        ];
    }

    /**
     * Integer and decimal spellings of one amount; the integer is null when the amount is fractional.
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function amounts(int|string|null $int, ?string $decimal): array
    {
        if ($decimal !== null) {
            $normalized = rtrim(rtrim(bcadd($decimal, '0', 12), '0'), '.');

            return [str_contains($normalized, '.') ? null : (int) $normalized, $normalized];
        }

        return $int === null ? [null, null] : [(int) $int, (string) (int) $int];
    }

    /** @return array<string, mixed> */
    private function createRules(): array
    {
        $amount = ['nullable', 'integer', 'min:0', 'max:999999999999'];
        $decimal = ['nullable', 'regex:'.self::DECIMAL];

        return [
            'currency' => ['required', 'string', 'alpha', 'size:3'],
            'product' => ['nullable', 'string', new TenantExists(Product::class)],
            'product_data' => ['nullable', 'array'],
            'billing_scheme' => ['nullable', Rule::in(['per_unit', 'tiered'])],
            'unit_amount' => $amount,
            'unit_amount_decimal' => $decimal,
            'tiers_mode' => ['nullable', Rule::in(['graduated', 'volume'])],
            'tiers' => ['nullable', 'array', 'min:1', 'max:250'],
            'tiers.*.up_to' => ['required', $this->upToRule()],
            'tiers.*.unit_amount' => $amount,
            'tiers.*.unit_amount_decimal' => $decimal,
            'tiers.*.flat_amount' => $amount,
            'tiers.*.flat_amount_decimal' => $decimal,
            'transform_quantity' => ['nullable', 'array'],
            'transform_quantity.divide_by' => ['required_with:transform_quantity', 'integer', 'min:1', 'max:1000000'],
            'transform_quantity.round' => ['required_with:transform_quantity', Rule::in(['up', 'down'])],
            'recurring' => ['nullable', 'array'],
            'recurring.interval' => ['required_with:recurring', Rule::in(array_keys(self::MAX_INTERVAL_COUNT))],
            'recurring.interval_count' => ['nullable', 'integer', 'min:1'],
            'recurring.usage_type' => ['nullable', Rule::in(['licensed', 'metered'])],
            'recurring.meter' => ['nullable', 'string', new TenantExists(BillingMeter::class)],
            'recurring.aggregate_usage' => ['nullable', Rule::in(Price::AGGREGATE_USAGE)],
            'lookup_key' => ['nullable', 'string', 'max:200'],
            'transfer_lookup_key' => ['boolean'],
            'nickname' => ['nullable', 'string', 'max:250'],
            'tax_behavior' => ['nullable', Rule::in(['inclusive', 'exclusive', 'unspecified'])],
            'metadata' => ['nullable', new Metadata],
            'active' => ['boolean'],
            'currency_options' => ['nullable', 'array', 'max:50'],
        ] + $this->optionRules();
    }
}
