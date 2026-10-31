<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use App\Models\Price;

/**
 * Price math on exact decimals (bcmath). Rounds once per line, half away from zero.
 */
final class PriceCalculator
{
    private const SCALE = 12;

    public static function amount(Price $price, int $quantity): int
    {
        $quantity = max(0, $quantity);

        if ($price->billing_scheme === 'tiered') {
            return self::round(self::tiered($price, $quantity));
        }

        $transform = $price->transform_quantity;

        if ($transform) {
            $divideBy = max(1, (int) $transform['divide_by']);
            $quantity = ($transform['round'] ?? 'up') === 'down'
                ? intdiv($quantity, $divideBy)
                : intdiv($quantity + $divideBy - 1, $divideBy);
        }

        return self::round(bcmul((string) $quantity, self::unit($price->unit_amount_decimal, $price->unit_amount), self::SCALE));
    }

    private static function tiered(Price $price, int $quantity): string
    {
        $tiers = array_values($price->tiers ?? []);

        if ($tiers === []) {
            return '0';
        }

        // Zero usage bills only the first tier's flat fee, in both modes.
        if ($quantity === 0) {
            return self::flat($tiers[0]);
        }

        if ($price->tiers_mode === 'volume') {
            foreach ($tiers as $tier) {
                if (self::upTo($tier) >= $quantity) {
                    return self::tierAmount($tier, $quantity);
                }
            }

            return self::tierAmount(end($tiers), $quantity);
        }

        $total = '0';
        $lower = 0;

        foreach ($tiers as $tier) {
            $upper = self::upTo($tier);

            if ($quantity > $lower) {
                $total = bcadd($total, self::tierAmount($tier, min($quantity, $upper) - $lower), self::SCALE);
            }

            if ($quantity <= $upper) {
                break;
            }

            $lower = $upper;
        }

        return $total;
    }

    /** @param  array<string, mixed>  $tier */
    private static function tierAmount(array $tier, int $units): string
    {
        $unit = self::unit($tier['unit_amount_decimal'] ?? null, $tier['unit_amount'] ?? null);

        return bcadd(bcmul((string) $units, $unit, self::SCALE), self::flat($tier), self::SCALE);
    }

    /** @param  array<string, mixed>  $tier */
    private static function flat(array $tier): string
    {
        return self::unit($tier['flat_amount_decimal'] ?? null, $tier['flat_amount'] ?? null);
    }

    /** @param  array<string, mixed>  $tier */
    private static function upTo(array $tier): int
    {
        return $tier['up_to'] === 'inf' || $tier['up_to'] === null ? PHP_INT_MAX : (int) $tier['up_to'];
    }

    private static function unit(?string $decimal, int|string|null $integer): string
    {
        return $decimal ?? (string) ($integer ?? 0);
    }

    public static function round(string $value): int
    {
        $negative = str_starts_with($value, '-');
        $rounded = bcadd(bcadd(ltrim($value, '-'), '0.5', self::SCALE), '0', 0);

        if (bccomp($rounded, (string) PHP_INT_MAX, 0) > 0) {
            throw BillingException::invalid('The computed amount is too large.');
        }

        return (int) ($negative ? '-'.$rounded : $rounded);
    }
}
