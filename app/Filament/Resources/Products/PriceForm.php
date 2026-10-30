<?php

namespace App\Filament\Resources\Products;

use App\Filament\Support\Currencies;
use App\Models\BillingMeter;
use App\Models\Price;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;

final class PriceForm
{
    /** @return list<mixed> */
    public static function schema(): array
    {
        $recurring = fn (Get $get) => $get('type') === 'recurring';
        $metered = fn (Get $get) => $get('type') === 'recurring' && $get('usage_type') === 'metered';
        $perUnit = fn (Get $get) => $get('billing_scheme') !== 'tiered';
        $tiered = fn (Get $get) => $get('billing_scheme') === 'tiered';
        $money = ['numeric', 'min:0', 'regex:/^\d+(\.\d+)?$/'];

        return [
            Select::make('currency')->options(Currencies::options())->default(Currencies::default())->required()->searchable(),
            Select::make('type')->options(['recurring' => 'Recurring', 'one_time' => 'One time'])->default('recurring')->required()->live(),
            Select::make('interval')->options(['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly'])
                ->default('month')->required()->visible($recurring),
            TextInput::make('interval_count')->label('Every N intervals')->numeric()->integer()->minValue(1)->default(1)->required()->visible($recurring),
            Select::make('usage_type')->options(['licensed' => 'Licensed (fixed or per seat)', 'metered' => 'Metered (usage based)'])
                ->default('licensed')->required()->live()->visible($recurring),
            Select::make('meter')->options(fn () => BillingMeter::query()->where('status', 'active')->orderBy('display_name')->pluck('display_name', 'id')->all())
                ->helperText('Optional. Link the price to a billing meter.')->visible($metered),
            Select::make('billing_scheme')->label('Pricing model')->options(['per_unit' => 'Standard (per unit)', 'tiered' => 'Tiered'])
                ->default('per_unit')->required()->live(),
            TextInput::make('unit_amount')->label('Amount')->required()->rules($money)->visible($perUnit)
                ->helperText('In major units, e.g. 9.99'),
            Select::make('tiers_mode')->label('Tier mode')->options(['graduated' => 'Graduated', 'volume' => 'Volume'])
                ->default('graduated')->required()->visible($tiered),
            Repeater::make('tiers')->columns(3)->columnSpanFull()->visible($tiered)->minItems(1)->required()
                ->default([['up_to' => null, 'unit_amount' => null, 'flat_amount' => null]])
                ->addActionLabel('Add tier')
                ->schema([
                    TextInput::make('up_to')->label('Up to (units)')->numeric()->integer()->minValue(1)
                        ->helperText('Leave empty on the last tier (no upper limit).'),
                    TextInput::make('unit_amount')->label('Per unit')->rules($money),
                    TextInput::make('flat_amount')->label('Flat fee')->rules($money),
                ]),
            TextInput::make('nickname')->maxLength(250),
            TextInput::make('lookup_key')->maxLength(200),
            Select::make('tax_behavior')->options(['unspecified' => 'Unspecified', 'exclusive' => 'Exclusive', 'inclusive' => 'Inclusive'])->default('unspecified'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  form state of one price
     * @return array<string, mixed> PriceService input (without the product)
     */
    public static function payload(array $data): array
    {
        $currency = strtolower($data['currency']);
        $input = array_filter([
            'currency' => $currency,
            'nickname' => ($data['nickname'] ?? '') !== '' ? $data['nickname'] : null,
            'lookup_key' => ($data['lookup_key'] ?? '') !== '' ? $data['lookup_key'] : null,
            'tax_behavior' => $data['tax_behavior'] ?? 'unspecified',
        ], fn ($v) => $v !== null);

        if (($data['type'] ?? 'recurring') === 'recurring') {
            $input['recurring'] = array_filter([
                'interval' => $data['interval'] ?? 'month',
                'interval_count' => (int) ($data['interval_count'] ?? 1),
                'usage_type' => $data['usage_type'] ?? 'licensed',
                'meter' => ($data['usage_type'] ?? null) === 'metered' && ! empty($data['meter']) ? $data['meter'] : null,
            ], fn ($v) => $v !== null);
        }

        if (($data['billing_scheme'] ?? 'per_unit') === 'tiered') {
            $input['billing_scheme'] = 'tiered';
            $input['tiers_mode'] = $data['tiers_mode'] ?? 'graduated';
            $input['tiers'] = collect($data['tiers'] ?? [])->values()->map(fn (array $tier) => array_filter([
                'up_to' => ($tier['up_to'] ?? '') === '' || $tier['up_to'] === null ? 'inf' : (int) $tier['up_to'],
                'unit_amount' => Currencies::toMinor($tier['unit_amount'] ?? null, $currency),
                'flat_amount' => Currencies::toMinor($tier['flat_amount'] ?? null, $currency),
            ], fn ($v) => $v !== null))->all();
        } else {
            $input['billing_scheme'] = 'per_unit';
            $input['unit_amount'] = Currencies::toMinor($data['unit_amount'] ?? null, $currency);
        }

        return $input;
    }

    public static function describe(Price $price): string
    {
        $currency = $price->currency;

        $amount = match (true) {
            $price->billing_scheme === 'tiered' => 'Tiered ('.$price->tiers_mode.', '.count($price->tiers ?? []).' tiers)',
            $price->unit_amount !== null => Currencies::format($price->unit_amount, $currency),
            default => ($price->unit_amount_decimal ?? '0').' '.strtoupper($currency).' (minor units)',
        };

        if (! $price->isRecurring()) {
            return $amount.' one time';
        }

        $interval = $price->recurring_interval->value;
        $every = $price->recurring_interval_count > 1 ? "every {$price->recurring_interval_count} {$interval}s" : "per {$interval}";

        return "{$amount} {$every}".($price->isMetered() ? ' (metered)' : '');
    }
}
