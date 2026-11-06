<?php

namespace App\Billing\Support;

/** Display formatting for integer minor units. */
final class Money
{
    private const ZERO_DECIMAL = ['bif', 'clp', 'djf', 'gnf', 'irr', 'irt', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'];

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

    /**
     * Amounts are in the currency's own minor units. On an account that displays tomans, rial amounts are shown
     * divided by ten as IRT; an amount stored in "irt" is already tomans. Persian output gets Persian digits and
     * separators (unless the account switched them off) and a Rial/Toman suffix.
     */
    public static function format(int $amount, string $currency, ?string $locale = null): string
    {
        $currency = strtolower($currency);
        $digits = self::digits($currency);
        $value = abs($amount) / (10 ** $digits);

        if ($currency === 'irr' && self::displaysToman()) {
            $currency = 'irt';
            $value = abs($amount) / 10;
            $digits = abs($amount) % 10 === 0 ? 0 : 1;
        }

        $persian = Locale::isPersian($locale);
        $digitsOn = Locale::usesPersianDigits($locale);
        $text = number_format($value, $digits, $digitsOn ? '٫' : '.', $digitsOn ? '٬' : ',');
        $text = $digitsOn ? Locale::digits($text, $locale) : $text;
        $sign = $amount < 0 ? '-' : '';

        if (! $persian) {
            return $sign.$text.' '.strtoupper($currency);
        }

        $unit = ['irr' => 'ریال', 'irt' => 'تومان'][$currency] ?? strtoupper($currency);

        return $sign.$text.' '.$unit;
    }

    private static function displaysToman(): bool
    {
        $context = app(BillingContext::class);

        return $context->active() && $context->account()->irr_display === 'irt';
    }
}
