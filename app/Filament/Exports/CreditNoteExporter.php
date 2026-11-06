<?php

namespace App\Filament\Exports;

use App\Models\CreditNote;
use Filament\Actions\Exports\ExportColumn;

class CreditNoteExporter extends BillingExporter
{
    protected static ?string $model = CreditNote::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('Credit note'),
            static::text('number'),
            ExportColumn::make('invoice_id')->label('Invoice'),
            ExportColumn::make('customer_id')->label('Customer'),
            ExportColumn::make('status'),
            ExportColumn::make('type'),
            ExportColumn::make('reason'),
            ExportColumn::make('currency'),
            static::money('subtotal'),
            static::money('tax'),
            static::money('total'),
            static::money('pre_payment_amount'),
            static::money('post_payment_amount'),
            static::money('credit_amount'),
            static::date('effective_at'),
            static::date('created_at', 'Created'),
        ];
    }
}
