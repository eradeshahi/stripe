<?php

namespace App\Billing\Enums;

use Carbon\CarbonImmutable;

enum RecurringInterval: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';

    /**
     * Add $count intervals to $date. Months and years never overflow, so an anchor
     * of Jan 31 yields Feb 28/29, then Mar 31 (always computed from the anchor).
     */
    public function add(CarbonImmutable $date, int $count): CarbonImmutable
    {
        return match ($this) {
            self::Day => $date->addDays($count),
            self::Week => $date->addWeeks($count),
            self::Month => $date->addMonthsNoOverflow($count),
            self::Year => $date->addYearsNoOverflow($count),
        };
    }
}
