<?php

namespace App\Filament\Exports;

use App\Models\Payment;
use Filament\Actions\Exports\ExportColumn;

class PaymentExporter extends BillingExporter
{
    protected static ?string $model = Payment::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('Payment'),
            ExportColumn::make('invoice_id')->label('Invoice'),
            ExportColumn::make('customer_id')->label('Customer'),
            ExportColumn::make('provider'),
            static::text('provider_reference'),
            ExportColumn::make('status'),
            ExportColumn::make('currency'),
            static::money('amount'),
            static::money('refunded_amount', 'Refunded'),
            ExportColumn::make('failure_code'),
            static::date('created_at', 'Created'),
        ];
    }
}
