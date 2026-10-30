<?php

namespace App\Filament\Support;

use App\Billing\Support\BillingContext;
use App\Billing\Support\Money;

/** Currency choices and major/minor unit conversion for dashboard forms (money is stored as integer minor units). */
final class Currencies
{
    private const ZERO_DECIMAL = ['bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'];

    private const COMMON = [
        'usd', 'eur', 'gbp', 'cad', 'aud', 'chf', 'sek', 'nok', 'dkk', 'pln', 'czk', 'huf', 'ron', 'try', 'aed',
        'sar', 'inr', 'sgd', 'hkd', 'jpy', 'krw', 'cny', 'brl', 'mxn', 'zar', 'nzd', 'ils', 'thb', 'myr', 'idr',
    ];

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::COMMON)->mapWithKeys(fn (string $c) => [$c => strtoupper($c)])->all();
    }

    public static function default(): string
    {
        $account = app(BillingContext::class)->account();

        return strtolower($account?->settings['default_currency'] ?? config('billing.default_currency', 'usd'));
    }

    public static function digits(string $currency): int
    {
        return in_array(strtolower($currency), self::ZERO_DECIMAL, true) ? 0 : 2;
    }

    public static function toMinor(string|int|float|null $major, string $currency): ?int
    {
        if ($major === null || $major === '') {
            return null;
        }

        $value = trim((string) $major);

        if (preg_match('/^-?\d+(\.\d+)?$/', $value) !== 1) {
            return null;
        }

        $scaled = bcmul($value, (string) (10 ** self::digits($currency)), 6);

        return (int) bcadd($scaled, $scaled[0] === '-' ? '-0.5' : '0.5', 0);
    }

    public static function fromMinor(?int $minor, string $currency): ?string
    {
        if ($minor === null) {
            return null;
        }

        return bcdiv((string) $minor, (string) (10 ** self::digits($currency)), self::digits($currency));
    }

    public static function format(?int $minor, ?string $currency): string
    {
        return $minor === null || $currency === null ? '-' : Money::format($minor, $currency);
    }
}
