<?php

namespace App\Filament\Resources\Customers;

use App\Billing\Support\Countries;
use App\Filament\Support\Currencies;
use App\Http\Rules\Metadata;
use App\Models\Customer;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;

final class CustomerForm
{
    /** @return list<mixed> */
    public static function schema(bool $creating = false): array
    {
        return [
            TextInput::make('name')->maxLength(256),
            TextInput::make('email')->email()->maxLength(512),
            TextInput::make('phone')->maxLength(20),
            TextInput::make('external_id')->label('External ID')->maxLength(255),
            Textarea::make('description')->maxLength(5000)->columnSpanFull(),
            Select::make('tax_exempt')->options(['none' => __('None'), 'exempt' => __('Exempt'), 'reverse' => __('Reverse charge')])->default('none')->required(),
            Select::make('currency')->options(Currencies::options())->searchable()->default(Currencies::default())
                ->helperText(__('Fixed once the customer has a balance or subscription.'))
                ->visible($creating),
            Fieldset::make(__('Address'))->columns(2)->columnSpanFull()->schema([
                TextInput::make('address.line1')->label('Line 1')->maxLength(200),
                TextInput::make('address.line2')->label('Line 2')->maxLength(200),
                TextInput::make('address.city')->label('City')->maxLength(100),
                TextInput::make('address.state')->label('State')->maxLength(100),
                TextInput::make('address.postal_code')->label('Postal code')->maxLength(30),
                Select::make('address.country')->label('Country (ISO code)')->options(fn () => Countries::names())->searchable(),
            ]),
            Textarea::make('invoice_settings.footer')->label('Invoice footer')->maxLength(5000)->columnSpanFull(),
            KeyValue::make('metadata')->rule(new Metadata(keyValueRows: true))->columnSpanFull(),
        ];
    }

    /** @return array<string, mixed> */
    public static function fill(Customer $customer): array
    {
        return [
            'name' => $customer->name,
            'email' => $customer->email,
            'phone' => $customer->phone,
            'external_id' => $customer->external_id,
            'description' => $customer->description,
            'tax_exempt' => $customer->tax_exempt,
            // Codes saved in lowercase before the country check still match the select's options.
            'address' => Countries::normalizeAddress($customer->address ?? []),
            'invoice_settings' => ['footer' => $customer->invoiceSettings()['footer']],
            'metadata' => $customer->metadata ?? [],
        ];
    }

    /**
     * Shapes form state for CustomerService; keys dropped from metadata are blanked so the service removes them.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function payload(array $data, ?Customer $customer = null): array
    {
        $data = self::blankToNull($data);

        if ($customer !== null) {
            $data['metadata'] = array_replace(array_fill_keys(array_keys($customer->metadata ?? []), ''), $data['metadata'] ?? []);
        } elseif (empty($data['metadata'])) {
            unset($data['metadata']);
        }

        if (isset($data['address'])) {
            $data['address'] = array_replace(['line1' => null, 'line2' => null, 'city' => null, 'state' => null, 'postal_code' => null, 'country' => null], $data['address']);
        }

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    private static function blankToNull(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = is_array($value) ? self::blankToNull($value) : ($value === '' ? null : $value);
        }

        return $data;
    }
}
