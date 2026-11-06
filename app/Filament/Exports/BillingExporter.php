<?php

namespace App\Filament\Exports;

use App\Billing\Reports\CsvCell;
use App\Billing\Support\Locale;
use App\Models\User;
use Closure;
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

    /** The export finishes in a queue job with no language: the notification is written in the requesting user's. */
    public static function getCompletedNotificationTitle(Export $export): string
    {
        return static::inOwnerLocale($export, fn () => parent::getCompletedNotificationTitle($export));
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return static::inOwnerLocale($export, function () use ($export) {
            $noun = __((string) str(class_basename(static::getModel()))->snake(' ')->lower());
            $rows = fn (int $count) => Locale::number($count).' '.trans_choice('row|rows', $count);

            $body = __('Your :noun export has completed and :rows exported.', ['noun' => $noun, 'rows' => $rows($export->successful_rows)]);

            if ($failed = $export->getFailedRowsCount()) {
                $body .= ' '.__(':rows failed to export.', ['rows' => $rows($failed)]);
            }

            return $body;
        });
    }

    private static function inOwnerLocale(Export $export, Closure $fn): string
    {
        $user = $export->user;

        return Locale::run($user instanceof User ? Locale::forUser($user, $user->account) : Locale::DEFAULT, $fn);
    }
}
