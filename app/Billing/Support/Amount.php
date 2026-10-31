<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;

/**
 * Checked integer money math: anything beyond MAX minor units is refused (400) instead of wrapping or
 * silently turning into a float.
 */
final class Amount
{
    public const MAX = 1_000_000_000_000_000;

    /** Accepts a native result (a float means it already overflowed) or a bcmath integer string. */
    public static function check(int|float|string $value): int
    {
        $ok = is_string($value)
            ? bccomp(ltrim($value, '-'), (string) self::MAX, 0) <= 0
            : is_int($value) && $value <= self::MAX && $value >= -self::MAX;

        if (! $ok) {
            throw BillingException::invalid('The computed amount is too large.');
        }

        return (int) $value;
    }

    public static function mul(int $a, int $b): int
    {
        return self::check(bcmul((string) $a, (string) $b, 0));
    }

    /** @param  iterable<int|float|string|null>  $values */
    public static function sum(iterable $values): int
    {
        $total = '0';

        foreach ($values as $value) {
            $total = bcadd($total, (string) (int) $value, 0);
        }

        return self::check($total);
    }

    public static function add(int ...$values): int
    {
        return self::sum($values);
    }
}
