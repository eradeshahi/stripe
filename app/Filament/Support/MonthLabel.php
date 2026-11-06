<?php

namespace App\Filament\Support;

use App\Billing\Support\JalaliDate;
use App\Billing\Support\Locale;
use Carbon\CarbonImmutable;

/** "Jan 2026" for a Y-m month, in the Jalali calendar ("فروردین 1405") when the dashboard is Persian. */
final class MonthLabel
{
    public static function of(string $month): string
    {
        $date = CarbonImmutable::createFromFormat('Y-m-d', $month.'-01', 'UTC');

        return Locale::isPersian() ? JalaliDate::format($date->addDays(14), 'LLLL yyyy', 'UTC') : $date->format('M Y');
    }
}
