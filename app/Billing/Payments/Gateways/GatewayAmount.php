<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Support\Money;

/** Exact conversions between our integer minor units and a gateway's decimal strings ("10.50"). Never floats. */
final class GatewayAmount
{
    public static function toDecimal(int $minor, string $currency): string
    {
        $digits = Money::digits(strtolower($currency));
        $sign = $minor < 0 ? '-' : '';
        $abs = (string) abs($minor);

        if ($digits === 0) {
            return $sign.$abs;
        }

        $abs = str_pad($abs, $digits + 1, '0', STR_PAD_LEFT);

        return $sign.substr($abs, 0, -$digits).'.'.substr($abs, -$digits);
    }

    /** Null when the string is not an exact amount in that currency (too many decimals, not a number). */
    public static function fromDecimal(string $decimal, string $currency): ?int
    {
        $digits = Money::digits(strtolower($currency));

        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', trim($decimal), $m)) {
            return null;
        }

        $fraction = rtrim($m[3] ?? '', '0');

        if (strlen($fraction) > $digits) {
            return null;
        }

        $value = ltrim($m[2].str_pad($fraction, $digits, '0'), '0');

        if (strlen($value) > 18) {
            return null;
        }

        return (int) ($m[1].($value === '' ? '0' : $value));
    }
}
