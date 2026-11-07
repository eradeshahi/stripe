<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Billing\Support\PricingTableTheme;
use App\Models\PaymentLink;
use App\Models\Price;
use App\Models\PricingTable;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Pricing tables are managed in the dashboard. Every price in a table gets its own payment link, created here and
 * deactivated again when the price leaves the table, so the table's buttons are ordinary payment links.
 */
class PricingTableService
{
    public const MAX_COLUMNS = 4;

    public const MAX_ORIGINS = 10;

    // https with a dotted host (a leading "*." needs at least two labels after it), or plain localhost for development.
    private const ORIGIN = '~^(https://(\*\.)?([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]*[a-z0-9])?|https?://(localhost|127\.0\.0\.1))(:\d{1,5})?$~';

    private const INTERVAL_RANK = ['day' => 0, 'week' => 1, 'month' => 2, 'year' => 3];

    public function __construct(private readonly PaymentLinkService $links) {}

    /**
     * @param  array<string, mixed>  $input  name, active, allow_promotion_codes, allowed_origins[], appearance{primary_color, background_color},
     *                                       columns[]{product, highlighted, features[], button_text, prices[]: price id or {price, button_text, trial_period_days}}
     */
    public function create(array $input): PricingTable
    {
        $data = $this->validated($input);

        return DB::transaction(function () use ($data): PricingTable {
            $table = PricingTable::create([
                'public_token' => PaymentLink::newToken(),
                'name' => $data['name'],
                'active' => $data['active'],
                'allow_promotion_codes' => $data['allow_promotion_codes'],
                'allowed_origins' => $data['allowed_origins'] ?: null,
                'appearance' => $data['appearance'],
                'columns' => [],
            ]);

            $table->update(['columns' => $this->withLinks($table, $data, [], false)]);

            return $table;
        });
    }

    /** @param  array<string, mixed>  $input  same as create(); the whole definition is replaced */
    public function update(PricingTable $table, array $input): PricingTable
    {
        $data = $this->validated($input);

        return DB::transaction(function () use ($table, $data): PricingTable {
            $table = PricingTable::query()->lockForUpdate()->findOrFail($table->id);
            $previous = $table->columns;

            $links = $this->withLinks($table, $data, $previous, $table->allow_promotion_codes !== $data['allow_promotion_codes']);

            $table->update([
                'name' => $data['name'],
                'active' => $data['active'],
                'allow_promotion_codes' => $data['allow_promotion_codes'],
                'allowed_origins' => $data['allowed_origins'] ?: null,
                'appearance' => $data['appearance'],
                'columns' => $links,
            ]);

            $this->deactivateRemoved($previous, $links);

            return $table;
        });
    }

    public function delete(PricingTable $table): void
    {
        DB::transaction(function () use ($table): void {
            $table = PricingTable::query()->lockForUpdate()->findOrFail($table->id);
            $this->deactivateRemoved($table->columns, []);
            $table->delete();
        });
    }

    /**
     * What the hosted page shows: one card per column with a price for each billing interval of the table.
     * Archived prices and products are left out. Run inside the table's billing context.
     *
     * Prices show in $currency when every offered price has an amount in it; the buttons carry it to the payment link.
     * With more than one such currency the page offers a switch (`currencies`).
     *
     * @return array{intervals: array<string, string>, columns: list<array<string, mixed>>, currency: ?string, currencies: list<string>, css: string}
     */
    public function present(PricingTable $table, ?string $currency = null): array
    {
        $products = Product::query()->whereIn('id', array_column($table->columns, 'product_id'))->where('active', true)->get()->keyBy('id');
        $prices = Price::query()->whereIn('id', collect($table->columns)->flatMap(fn ($c) => array_column($c['prices'], 'price_id'))->all())->where('active', true)->get()->keyBy('id');
        $links = PaymentLink::query()->whereIn('id', $table->paymentLinkIds())->where('active', true)->get()->keyBy('id');

        $shown = [];

        foreach ($table->columns as $column) {
            foreach ($column['prices'] as $entry) {
                if (isset($products[$column['product_id']], $prices[$entry['price_id']], $links[$entry['payment_link_id']])) {
                    $shown[] = $prices[$entry['price_id']];
                }
            }
        }

        $common = $shown === [] ? [] : array_values(array_intersect(...array_map(fn (Price $price) => $price->currencies(), $shown)));
        $currency = $currency !== null ? strtolower($currency) : null;
        $chosen = in_array($currency, $common, true) ? $currency : (in_array($shown[0]->currency ?? null, $common, true) ? $shown[0]->currency : ($common[0] ?? null));

        $columns = [];
        $intervals = [];

        foreach ($table->columns as $column) {
            $product = $products[$column['product_id']] ?? null;
            $offered = [];

            foreach ($column['prices'] as $entry) {
                $price = $prices[$entry['price_id']] ?? null;
                $link = $links[$entry['payment_link_id']] ?? null;

                if ($product && $price && $link) {
                    $key = self::intervalKey($price);
                    $intervals[$key] = self::intervalLabel($price);
                    $billed = $chosen ? $price->billedIn($chosen) : $price;
                    $url = count($common) > 1 ? $link->url().'?currency='.$chosen : $link->url();
                    $trial = $entry['trial_period_days'] ?? null;
                    $offered[$key] = ['amount' => self::amountLabel($billed), 'suffix' => self::suffix($price), 'url' => $url, 'trial_period_days' => $trial,
                        'button_text' => ($entry['button_text'] ?? null) ?: ($column['button_text'] ?: ($trial ? __('Start trial') : __('Subscribe')))];
                }
            }

            if ($offered !== []) {
                $columns[] = ['name' => $product->name, 'description' => $product->description, 'highlighted' => (bool) $column['highlighted'],
                    'features' => $column['features'] ?? [], 'prices' => $offered];
            }
        }

        uksort($intervals, fn (string $a, string $b) => self::order($a) <=> self::order($b));

        return ['intervals' => $intervals, 'columns' => $columns, 'currency' => $chosen, 'currencies' => count($common) > 1 ? $common : [], 'css' => PricingTableTheme::css($table->appearance)];
    }

    /** "month:1", "year:1": prices that share a key are alternatives of the same toggle position. */
    public static function intervalKey(Price $price): string
    {
        return $price->recurring_interval->value.':'.$price->recurring_interval_count;
    }

    public static function intervalLabel(Price $price): string
    {
        $interval = $price->recurring_interval->value;

        return $price->recurring_interval_count === 1
            ? __(['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly'][$interval])
            : ucfirst(Locale::interval($interval, $price->recurring_interval_count));
    }

    private static function suffix(Price $price): string
    {
        return Locale::interval($price->recurring_interval->value, $price->recurring_interval_count);
    }

    private static function amountLabel(Price $price): string
    {
        return match (true) {
            $price->unit_amount !== null => Money::format($price->unit_amount, $price->currency),
            $price->isMetered() => __('Usage based'),
            default => __('Tiered pricing'),
        };
    }

    private static function order(string $key): int
    {
        [$interval, $count] = explode(':', $key);

        return self::INTERVAL_RANK[$interval] * 1000 + (int) $count;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{name: string, active: bool, allow_promotion_codes: bool, allowed_origins: list<string>, appearance: ?array<string, string>, columns: list<array<string, mixed>>}
     */
    private function validated(array $input): array
    {
        foreach (is_array($input['columns'] ?? null) ? $input['columns'] : [] as $i => $column) {
            if (is_array($column['prices'] ?? null)) {
                $input['columns'][$i]['prices'] = array_map(fn ($entry) => is_string($entry) ? ['price' => $entry] : $entry, $column['prices']);
            }
        }

        if (is_array($input['allowed_origins'] ?? null)) {
            $input['allowed_origins'] = array_map(fn ($o) => is_string($o) ? rtrim(strtolower(trim($o)), '/') : $o, $input['allowed_origins']);
        }

        $data = Validator::validate($input, [
            'name' => ['required', 'string', 'max:200'],
            'active' => ['nullable', 'boolean'],
            'allow_promotion_codes' => ['nullable', 'boolean'],
            'allowed_origins' => ['nullable', 'array', 'max:'.self::MAX_ORIGINS],
            'allowed_origins.*' => ['string', 'max:255', 'regex:'.self::ORIGIN],
            'columns' => ['required', 'array', 'min:1', 'max:'.self::MAX_COLUMNS],
            'columns.*.product' => ['required', 'string'],
            'columns.*.highlighted' => ['nullable', 'boolean'],
            'columns.*.features' => ['nullable', 'array', 'max:12'],
            'columns.*.features.*' => ['string', 'max:150'],
            'columns.*.button_text' => ['nullable', 'string', 'max:40'],
            'columns.*.prices' => ['required', 'array', 'min:1', 'max:4'],
            'columns.*.prices.*' => ['array'],
            'columns.*.prices.*.price' => ['required', 'string'],
            'columns.*.prices.*.button_text' => ['nullable', 'string', 'max:40'],
            'columns.*.prices.*.trial_period_days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'appearance' => ['nullable', 'array:primary_color,background_color'],
            'appearance.primary_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'appearance.background_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], [
            'allowed_origins.*.regex' => 'Each allowed origin must look like https://example.com (no path; * allowed as a leading subdomain).',
            'appearance.*.regex' => 'Colors must be hex values like #1d4ed8.',
        ]);

        $columns = array_values(array_map(fn (array $column) => $this->column($column), $data['columns']));

        if (count(array_filter($columns, fn (array $c) => $c['highlighted'])) > 1) {
            throw BillingException::invalid('Only one product can be highlighted.', 'columns');
        }

        if (count(array_unique(array_column($columns, 'product_id'))) !== count($columns)) {
            throw BillingException::invalid('A product may appear only once in a pricing table.', 'columns');
        }

        return [
            'name' => $data['name'],
            'active' => (bool) ($data['active'] ?? true),
            'allow_promotion_codes' => (bool) ($data['allow_promotion_codes'] ?? false),
            'allowed_origins' => array_values(array_unique($data['allowed_origins'] ?? [])),
            'appearance' => array_filter([
                'primary_color' => PricingTableTheme::color($data['appearance']['primary_color'] ?? null),
                'background_color' => PricingTableTheme::color($data['appearance']['background_color'] ?? null),
            ]) ?: null,
            'columns' => $columns,
        ];
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array{product_id: string, highlighted: bool, features: list<string>, button_text: ?string, prices: list<array{price: string, button_text: ?string, trial_period_days: ?int}>}
     */
    private function column(array $column): array
    {
        $entries = array_values($column['prices']);
        $ids = array_column($entries, 'price');

        $product = Product::query()->find($column['product']) ?? throw BillingException::noSuch("No such product: ':id'", 'columns', replace: ['id' => $column['product']]);

        if (! $product->active) {
            throw BillingException::invalid("Product ':id' is archived.", 'columns', replace: ['id' => $product->id]);
        }

        $prices = Price::query()->whereIn('id', array_unique($ids))->get()->keyBy('id');
        $keys = [];

        foreach ($ids as $id) {
            $price = $prices[$id] ?? throw BillingException::noSuch("No such price: ':id'", 'columns', replace: ['id' => $id]);

            if ($price->product_id !== $product->id) {
                throw BillingException::invalid("Price ':id' does not belong to product ':id2'.", 'columns', replace: ['id' => $id, 'id2' => $product->id]);
            }

            if (! $price->isRecurring()) {
                throw BillingException::invalid("Price ':id' is not recurring; pricing tables sell subscriptions.", 'columns', replace: ['id' => $id]);
            }

            $price->assertUsable();

            if (in_array($key = self::intervalKey($price), $keys, true)) {
                throw BillingException::invalid('A product can have only one price per billing interval.', 'columns');
            }

            $keys[] = $key;
        }

        return [
            'product_id' => $product->id,
            'highlighted' => (bool) ($column['highlighted'] ?? false),
            'features' => array_values(array_filter(array_map('trim', $column['features'] ?? []), fn ($f) => $f !== '')),
            'button_text' => filled($column['button_text'] ?? null) ? trim($column['button_text']) : null,
            'prices' => array_map(fn (array $entry) => [
                'price' => $entry['price'],
                'button_text' => filled($entry['button_text'] ?? null) ? trim($entry['button_text']) : null,
                'trial_period_days' => isset($entry['trial_period_days']) ? (int) $entry['trial_period_days'] : null,
            ], $entries),
        ];
    }

    /**
     * Reuses the payment link of a price that stays in the table and creates one for every new price. The links are
     * active exactly when the table is, so an inactive table sells nothing through links copied from it earlier, and
     * carry the entry's trial (subscription_data.trial_period_days).
     *
     * @param  array{active: bool, allow_promotion_codes: bool, columns: list<array<string, mixed>>}  $data  validated input
     * @param  list<array<string, mixed>>  $previous  stored columns before this change
     * @param  bool  $syncPromotionCodes  push allow_promotion_codes to the reused links (the table setting changed)
     * @return list<array<string, mixed>> columns as stored
     */
    private function withLinks(PricingTable $table, array $data, array $previous, bool $syncPromotionCodes): array
    {
        $existing = collect($previous)->flatMap(fn ($c) => $c['prices'])->pluck('payment_link_id', 'price_id');
        $usable = PaymentLink::query()->whereIn('id', $existing->values()->all())->get()->keyBy('id');
        ['active' => $active, 'allow_promotion_codes' => $promotionCodes] = $data;

        return array_map(function (array $column) use ($table, $existing, $usable, $active, $promotionCodes, $syncPromotionCodes): array {
            $column['prices'] = array_map(function (array $entry) use ($table, $existing, $usable, $active, $promotionCodes, $syncPromotionCodes): array {
                $priceId = $entry['price'];
                $trial = $entry['trial_period_days'];
                $link = $usable[$existing[$priceId] ?? null] ?? null;

                if ($link) {
                    $changes = array_filter([
                        'active' => $link->active !== $active ? $active : null,
                        'allow_promotion_codes' => $syncPromotionCodes && $link->allow_promotion_codes !== $promotionCodes ? $promotionCodes : null,
                        'subscription_data' => ($link->subscription_data['trial_period_days'] ?? null) !== $trial ? ['trial_period_days' => $trial] : null,
                    ], fn ($v) => $v !== null);
                    $link = $changes ? $this->links->update($link, $changes) : $link;
                } else {
                    $link = $this->links->create(array_filter([
                        'line_items' => [['price' => $priceId]],
                        'active' => $active,
                        'allow_promotion_codes' => $promotionCodes,
                        'subscription_data' => $trial ? ['trial_period_days' => $trial] : null,
                        'metadata' => ['pricing_table' => $table->id],
                    ], fn ($v) => $v !== null));
                }

                return ['price_id' => $priceId, 'payment_link_id' => $link->id, 'button_text' => $entry['button_text'], 'trial_period_days' => $trial];
            }, $column['prices']);

            return $column;
        }, $data['columns']);
    }

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     */
    private function deactivateRemoved(array $before, array $after): void
    {
        $kept = collect($after)->flatMap(fn ($c) => array_column($c['prices'], 'payment_link_id'))->all();
        $removed = collect($before)->flatMap(fn ($c) => array_column($c['prices'], 'payment_link_id'))->diff($kept)->values()->all();

        foreach (PaymentLink::query()->whereIn('id', $removed)->where('active', true)->get() as $link) {
            $this->links->update($link, ['active' => false]);
        }
    }
}
