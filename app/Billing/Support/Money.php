<?php

namespace App\Billing\Support;

/** Display formatting for integer minor units. */
final class Money
{
    private const ZERO_DECIMAL = ['bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'];

    private const THREE_DECIMAL = ['bhd', 'iqd', 'jod', 'kwd', 'lyd', 'omr', 'tnd'];

    public static function digits(string $currency): int
    {
        $currency = strtolower($currency);

        return match (true) {
            in_array($currency, self::ZERO_DECIMAL, true) => 0,
            in_array($currency, self::THREE_DECIMAL, true) => 3,
            default => 2,
        };
    }

    /** Decimal text typed by a person ("12.50") to integer minor units. */
    public static function toMinor(string|int|float $amount, string $currency): int
    {
        $value = is_float($amount) ? number_format($amount, 6, '.', '') : trim((string) $amount);

        if (preg_match('/^-?\d+(\.\d+)?$/', $value) !== 1) {
            throw new \InvalidArgumentException("Invalid amount [{$value}].");
        }

        $scaled = bcmul($value, (string) (10 ** self::digits($currency)), 6);

        return (int) bcadd($scaled, $scaled[0] === '-' ? '-0.5' : '0.5', 0);
    }

    public static function format(int $amount, string $currency): string
    {
        $currency = strtolower($currency);
        $digits = self::digits($currency);
        $value = number_format(abs($amount) / (10 ** $digits), $digits, '.', ',');

        return ($amount < 0 ? '-' : '').$value.' '.strtoupper($currency);
    }
}
