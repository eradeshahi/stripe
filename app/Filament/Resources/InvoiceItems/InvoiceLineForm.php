<?php

namespace App\Filament\Resources\InvoiceItems;

use App\Billing\Support\Money;
use App\Filament\Support\Currencies;
use App\Models\Price;
use App\Models\TaxRate;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;

/** Form fields and service payload shared by pending invoice items and lines added to a draft invoice. */
final class InvoiceLineForm
{
    /** @return list<mixed> */
    public static function fields(?string $currency = null): array
    {
        return [
            ToggleButtons::make('kind')->label('Charge')->inline()->required()->live()->default('custom')
                ->options(['custom' => __('Custom amount'), 'price' => __('Price')]),
            Select::make('price')->searchable()->required()
                ->visible(fn (Get $get) => $get('kind') === 'price')
                ->getSearchResultsUsing(fn (string $search) => self::prices($currency)
                    ->whereHas('product', fn (Builder $q) => $q->whereLike('name', "%{$search}%"))
                    ->limit(50)->get()->mapWithKeys(fn (Price $p) => [$p->id => self::priceLabel($p)])->all())
                ->options(fn () => self::prices($currency)->limit(50)->get()->mapWithKeys(fn (Price $p) => [$p->id => self::priceLabel($p)])->all())
                ->getOptionLabelUsing(fn ($value) => ($p = Price::query()->with('product')->find($value)) ? self::priceLabel($p) : $value),
            TextInput::make('description')->maxLength(5000)
                ->required(fn (Get $get) => $get('kind') !== 'price')
                ->helperText(fn (Get $get) => $get('kind') === 'price' ? __('Defaults to the product name.') : null),
            TextInput::make('unit_amount')->label('Unit amount')->numeric()->required()
                ->visible(fn (Get $get) => $get('kind') !== 'price')
                ->helperText(__('In major units, for example 12.50. Negative amounts are credits.')),
            TextInput::make('quantity')->numeric()->integer()->minValue(1)->default(1)->required(),
            Select::make('tax_rates')->label('Tax rates')->multiple()->searchable()->preload()
                ->options(fn () => TaxRate::query()->where('active', true)->limit(100)->get()
                    ->mapWithKeys(fn (TaxRate $t) => [$t->id => $t->display_name.' ('.rtrim(rtrim((string) $t->percentage, '0'), '.').'%'.($t->inclusive ? ', '.__('inclusive') : '').')'])->all()),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function payload(array $data, string $currency): array
    {
        $payload = ['quantity' => (int) ($data['quantity'] ?? 1)];

        if (($data['kind'] ?? 'custom') === 'price') {
            $payload['price'] = $data['price'];
        } else {
            $payload['unit_amount'] = Currencies::toMinor($data['unit_amount'], $currency) ?? 0;
        }

        if (filled($data['description'] ?? null)) {
            $payload['description'] = $data['description'];
        }

        if (! empty($data['tax_rates'])) {
            $payload['tax_rates'] = array_values($data['tax_rates']);
        }

        return $payload;
    }

    /** @return Builder<Price> */
    private static function prices(?string $currency): Builder
    {
        return Price::query()->with('product')->where('active', true)->where('type', 'one_time')
            ->whereHas('product', fn (Builder $q) => $q->where('active', true))
            ->when($currency, fn (Builder $q) => $q->where('currency', $currency));
    }

    private static function priceLabel(Price $price): string
    {
        return trim(($price->product?->name ?? '').' '.($price->nickname ?? '')).' - '.($price->unit_amount === null ? 'tiered' : Money::format((int) $price->unit_amount, $price->currency));
    }
}
