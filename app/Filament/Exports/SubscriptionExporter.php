<?php

namespace App\Filament\Exports;

use App\Models\Subscription;
use Filament\Actions\Exports\ExportColumn;

class SubscriptionExporter extends BillingExporter
{
    protected static ?string $model = Subscription::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('Subscription'),
            ExportColumn::make('customer_id')->label('Customer'),
            ExportColumn::make('status'),
            ExportColumn::make('currency'),
            ExportColumn::make('collection_method'),
            static::date('start_date'),
            static::date('current_period_start'),
            static::date('current_period_end'),
            static::date('trial_end'),
            static::flag('cancel_at_period_end'),
            static::date('canceled_at'),
            static::date('ended_at'),
            static::date('created_at', 'Created'),
        ];
    }
}
