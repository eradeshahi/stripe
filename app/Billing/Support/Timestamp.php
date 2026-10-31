<?php

namespace App\Billing\Support;

/** Unix timestamps from request input, bounded to what Carbon and datetime columns can hold. */
final class Timestamp
{
    /** 9999-12-31T23:59:59Z. */
    public const MAX = 253402300799;

    public static function isValid(mixed $value): bool
    {
        return is_numeric($value) && abs((float) $value) <= self::MAX;
    }
}
