<?php

namespace App\Billing\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Date display for people: the account's time zone, and the Jalali calendar when the active locale is Persian.
 * date() and dateTime() are numeric (1405/01/01); format() keeps the caller's PHP pattern (month names included).
 */
final class LocalDate
{
    public static function format(DateTimeInterface|int|string|null $date, string $phpPattern = 'M j, Y'): ?string
    {
        return self::render($date, $phpPattern, null);
    }

    public static function date(DateTimeInterface|int|string|null $date): ?string
    {
        return self::render($date, 'M j, Y', JalaliDate::DATE);
    }

    public static function dateTime(DateTimeInterface|int|string|null $date): ?string
    {
        return self::render($date, 'M j, Y H:i', JalaliDate::DATE_TIME);
    }

    private static function render(DateTimeInterface|int|string|null $date, string $phpPattern, ?string $jalaliPattern): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        $moment = $date instanceof DateTimeInterface
            ? CarbonImmutable::instance($date)
            : (is_int($date) ? CarbonImmutable::createFromTimestampUTC($date) : CarbonImmutable::parse($date));
        $zone = Locale::timezone();

        return Locale::isPersian()
            ? JalaliDate::format($moment, $jalaliPattern ?? JalaliDate::fromPhpPattern($phpPattern), $zone)
            : ($zone === 'UTC' ? $moment : $moment->setTimezone($zone))->format($phpPattern);
    }
}
