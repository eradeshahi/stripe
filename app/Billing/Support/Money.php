<?php

namespace App\Billing\Support;

/** Display formatting for integer minor units. */
final class Money
{
    private const ZERO_DECIMAL = ['bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'];

    public static function format(int $amount, string $currency): string
    {
        $currency = strtolower($currency);
        $digits = in_array($currency, self::ZERO_DECIMAL, true) ? 0 : 2;
        $value = number_format(abs($amount) / (10 ** $digits), $digits, '.', ',');

        return ($amount < 0 ? '-' : '').$value.' '.strtoupper($currency);
    }
}
