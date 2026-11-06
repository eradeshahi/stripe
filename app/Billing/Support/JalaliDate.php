<?php

namespace App\Billing\Support;

use Carbon\Carbon;
use DateTimeInterface;
use IntlDateFormatter;

/** Jalali (Persian calendar) formatting through ICU; `Locale::usesPersianDigits()` decides the digit set by default. */
final class JalaliDate
{
    public const DATE = 'yyyy/MM/dd';

    public const DATE_TIME = 'yyyy/MM/dd HH:mm';

    public const LONG_DATE = 'd MMMM yyyy';

    /** @var array<string, IntlDateFormatter> */
    private static array $formatters = [];

    /** @param  string  $pattern  ICU pattern, see fromPhpPattern() to reuse a PHP date() pattern */
    public static function format(DateTimeInterface|int|string $date, string $pattern = self::DATE, ?string $timezone = null, ?bool $persianDigits = null): string
    {
        $timestamp = match (true) {
            $date instanceof DateTimeInterface => $date->getTimestamp(),
            is_int($date) => $date,
            default => Carbon::parse($date)->getTimestamp(),
        };

        $persianDigits ??= Locale::usesPersianDigits('fa');
        $timezone ??= Locale::timezone();
        $key = "{$timezone}|{$pattern}|".(int) $persianDigits;

        self::$formatters[$key] ??= new IntlDateFormatter(
            'fa_IR@calendar=persian'.($persianDigits ? '' : ';numbers=latn'),
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            $timezone,
            IntlDateFormatter::TRADITIONAL,
            $pattern,
        );

        return self::$formatters[$key]->format($timestamp);
    }

    public static function date(DateTimeInterface|int|string $date, ?string $timezone = null, ?bool $persianDigits = null): string
    {
        return self::format($date, self::DATE, $timezone, $persianDigits);
    }

    public static function dateTime(DateTimeInterface|int|string $date, ?string $timezone = null, ?bool $persianDigits = null): string
    {
        return self::format($date, self::DATE_TIME, $timezone, $persianDigits);
    }

    /** Translates the PHP date() characters used in the dashboard ("M j, Y H:i") to an ICU pattern. */
    public static function fromPhpPattern(string $pattern): string
    {
        $map = ['d' => 'dd', 'j' => 'd', 'm' => 'MM', 'n' => 'M', 'M' => 'MMM', 'F' => 'MMMM', 'Y' => 'yyyy', 'y' => 'yy', 'H' => 'HH', 'G' => 'H', 'i' => 'mm', 's' => 'ss', 'D' => 'EEE', 'l' => 'EEEE'];
        $out = '';

        foreach (str_split($pattern) as $char) {
            $out .= $map[$char] ?? (ctype_alpha($char) ? "'{$char}'" : ($char === "'" ? "''" : $char));
        }

        return $out;
    }
}
