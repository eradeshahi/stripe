<?php

namespace App\Filament\Exports;

use App\Billing\Reports\CsvCell;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;

/**
 * Shared column helpers for the dashboard CSV exports. Money is a decimal in the major unit next to a currency
 * column, dates are ISO 8601 UTC, and text that a spreadsheet would run as a formula is quoted.
 */
abstract class BillingExporter extends Exporter
{
    protected static function text(string $name, ?string $label = null): ExportColumn
    {
        return ExportColumn::make($name)->label($label)->preventFormulaInjection();
    }

    protected static function money(string $name, ?string $label = null): ExportColumn
    {
        return ExportColumn::make($name)->label($label)
            ->formatStateUsing(fn ($state, Model $record) => $state === null ? null : CsvCell::amount((int) $state, $record->currency ?? 'usd'));
    }

    protected static function date(string $name, ?string $label = null): ExportColumn
    {
        return ExportColumn::make($name)->label($label)->formatStateUsing(fn ($state) => $state ? CsvCell::date($state) : null);
    }

    protected static function flag(string $name, ?string $label = null): ExportColumn
    {
        return ExportColumn::make($name)->label($label)->formatStateUsing(fn ($state) => $state ? 'true' : 'false');
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $noun = str(class_basename(static::getModel()))->snake(' ')->lower();
        $body = 'Your '.$noun.' export has completed and '.Number::format($export->successful_rows).' '.str('row')->plural($export->successful_rows).' exported.';

        if ($failed = $export->getFailedRowsCount()) {
            $body .= ' '.Number::format($failed).' '.str('row')->plural($failed).' failed to export.';
        }

        return $body;
    }
}
