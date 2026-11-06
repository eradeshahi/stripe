<?php

namespace App\Billing\Reports;

use App\Billing\Support\Money;
use Carbon\CarbonInterface;

/** Cell formatting shared by report runs and the dashboard exports. */
final class CsvCell
{
    /** Minor units as a decimal in the major unit ("-12.50"), the way Stripe's finance reports show money. */
    public static function amount(int $minor, string $currency): string
    {
        $digits = Money::digits($currency);
        $abs = (string) abs($minor);

        if ($digits === 0) {
            return ($minor < 0 ? '-' : '').$abs;
        }

        $abs = str_pad($abs, $digits + 1, '0', STR_PAD_LEFT);

        return ($minor < 0 ? '-' : '').substr($abs, 0, -$digits).'.'.substr($abs, -$digits);
    }

    public static function date(?CarbonInterface $at): string
    {
        return $at?->utc()->format('Y-m-d\TH:i:s\Z') ?? '';
    }

    /** Text a spreadsheet would run as a formula gets a leading quote; numbers are left alone. */
    public static function safe(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }
}
