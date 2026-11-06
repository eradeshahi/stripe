<?php

namespace App\Billing\Support;

/**
 * The terms a quote locked when it was finalized, active only while that quote is being accepted. The invoice and
 * subscription services consult it (product names, tax rates, coupons that lapsed since) so what they bill is what
 * the quote promised.
 */
final class QuoteTerms
{
    /** @var array<string, mixed>|null */
    private static ?array $terms = null;

    /**
     * @template T
     *
     * @param  array<string, mixed>|null  $terms  null (a quote finalized before terms were locked) changes nothing
     * @param  callable(): T  $callback
     * @return T
     */
    public static function using(?array $terms, callable $callback): mixed
    {
        $previous = self::$terms;
        self::$terms = $terms;

        try {
            return $callback();
        } finally {
            self::$terms = $previous;
        }
    }

    public static function active(): bool
    {
        return self::$terms !== null;
    }

    /** A price the quote being accepted locked: archived prices and products still bill (as Stripe allows). */
    public static function covers(?string $priceId): bool
    {
        return isset(self::$terms['prices'][$priceId]);
    }

    public static function name(?string $priceId): ?string
    {
        return self::$terms['prices'][$priceId]['name'] ?? null;
    }

    /** Default tax rates of the first invoice; null when nothing is locked. */
    public static function taxRates(): ?array
    {
        return self::$terms['tax_rates'] ?? null;
    }

    /**
     * Automatic tax: the rate each price was taxed at (null = untaxed). Null when the quote is not on automatic tax.
     *
     * @return array<string, ?string>|null
     */
    public static function automaticRates(): ?array
    {
        if (empty(self::$terms['automatic_tax'])) {
            return null;
        }

        return array_map(fn (array $price) => $price['tax_rate'] ?? null, self::$terms['prices'] ?? []);
    }
}
