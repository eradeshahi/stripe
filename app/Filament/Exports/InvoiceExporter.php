<?php

namespace App\Filament\Exports;

use App\Models\Invoice;
use Filament\Actions\Exports\ExportColumn;

class InvoiceExporter extends BillingExporter
{
    protected static ?string $model = Invoice::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('Invoice'),
            static::text('number'),
            ExportColumn::make('customer_id')->label('Customer'),
            static::text('customer_email'),
            ExportColumn::make('subscription_id')->label('Subscription'),
            ExportColumn::make('status'),
            ExportColumn::make('billing_reason'),
            ExportColumn::make('collection_method'),
            ExportColumn::make('currency'),
            static::money('subtotal'),
            static::money('total_discount_amount', 'Discount'),
            static::money('tax'),
            static::money('total'),
            static::money('amount_paid'),
            static::money('amount_remaining'),
            static::date('due_date'),
            static::date('paid_at'),
            static::date('created_at', 'Created'),
        ];
    }
}
