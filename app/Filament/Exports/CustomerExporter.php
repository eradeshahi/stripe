<?php

namespace App\Filament\Exports;

use App\Billing\Reports\CsvCell;
use App\Models\Customer;
use Filament\Actions\Exports\ExportColumn;

class CustomerExporter extends BillingExporter
{
    protected static ?string $model = Customer::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('Customer'),
            static::text('name'),
            static::text('email'),
            static::text('external_id'),
            ExportColumn::make('currency'),
            ExportColumn::make('balance')->formatStateUsing(fn ($state, Customer $record) => CsvCell::amount((int) $state, $record->currency ?? 'usd')),
            static::flag('delinquent'),
            ExportColumn::make('tax_exempt'),
            static::text('phone'),
            static::text('address.country', 'Country'),
            static::date('created_at', 'Created'),
        ];
    }
}
