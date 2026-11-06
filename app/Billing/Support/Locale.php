<?php

namespace App\Billing\Support;

use App\Models\Account;
use App\Models\Customer;
use App\Models\User;
use Closure;

/**
 * Which language a person sees. The API is never localized; the dashboard follows the user's override, then the
 * account; customer-facing pages and emails follow the customer's preferred_locales[0], then the account.
 */
final class Locale
{
    public const SUPPORTED = ['en', 'fa'];

    public const DEFAULT = 'en';

    private const PERSIAN_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    /** "fa-IR", "FA" and "fa_IR" all become "fa"; unsupported languages become null. */
    public static function normalize(?string $locale): ?string
    {
        $primary = strtolower(preg_split('/[-_]/', trim((string) $locale))[0] ?? '');

        return in_array($primary, self::SUPPORTED, true) ? $primary : null;
    }

    public static function forAccount(?Account $account): string
    {
        return self::normalize($account?->locale) ?? self::DEFAULT;
    }

    public static function forUser(?User $user, ?Account $account): string
    {
        return self::normalize($user?->locale) ?? self::forAccount($account);
    }

    public static function forCustomer(?Customer $customer, ?Account $account): string
    {
        return self::normalize($customer?->preferred_locales[0] ?? null) ?? self::forAccount($account);
    }

    /** The customer's language; needs an active billing context to look the customer up. */
    public static function forCustomerId(?string $customerId, ?Account $account): string
    {
        $customer = $customerId ? Customer::query()->withTrashed()->find($customerId) : null;

        return self::forCustomer($customer, $account);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function run(string $locale, Closure $fn): mixed
    {
        $previous = app()->getLocale();
        app()->setLocale($locale);

        try {
            return $fn();
        } finally {
            app()->setLocale($previous);
        }
    }

    public static function current(): string
    {
        return self::normalize(app()->getLocale()) ?? self::DEFAULT;
    }

    public static function isPersian(?string $locale = null): bool
    {
        return ($locale ? self::normalize($locale) : self::current()) === 'fa';
    }

    public static function dir(?string $locale = null): string
    {
        return self::isPersian($locale) ? 'rtl' : 'ltr';
    }

    /** The time zone people see dates in: the active account's, UTC outside a tenant context. */
    public static function timezone(): string
    {
        $context = app(BillingContext::class);
        $zone = $context->active() ? $context->account()->timezone : null;

        static $zones = null;
        $zones ??= array_flip(timezone_identifiers_list());

        return $zone && isset($zones[$zone]) ? $zone : 'UTC';
    }

    /** Persian digits apply only to Persian output, and the account can switch them off. */
    public static function usesPersianDigits(?string $locale = null): bool
    {
        if (! self::isPersian($locale)) {
            return false;
        }

        $context = app(BillingContext::class);

        return ! $context->active() || (bool) ($context->account()->persian_digits ?? true);
    }

    /** Swaps Latin digits for Persian ones when the active locale and account settings ask for it. */
    public static function digits(string|int|float $value, ?string $locale = null): string
    {
        $value = (string) $value;

        return self::usesPersianDigits($locale) ? strtr($value, array_combine(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], self::PERSIAN_DIGITS)) : $value;
    }

    public static function number(int|float $value, int $decimals = 0): string
    {
        $persian = self::usesPersianDigits();

        return self::digits(number_format($value, $decimals, $persian ? '٫' : '.', $persian ? '٬' : ','));
    }

    /**
     * Display text of an enum-like value ("past_due", "Active"): its Persian translation when the active locale is
     * Persian, otherwise the raw value (humanized on request).
     */
    public static function value(mixed $value, bool $humanize = false): string
    {
        $text = (string) ($value instanceof \BackedEnum ? $value->value : $value);

        if ($text !== '' && self::isPersian()) {
            foreach (["billing.values.{$text}", $text] as $key) {
                $translated = __($key);

                if (is_string($translated) && $translated !== $key) {
                    return $translated;
                }
            }
        }

        return $humanize ? str_replace('_', ' ', $text) : $text;
    }

    /** "per month" / "every 3 months" (just "month" / "3 months" when short). */
    public static function interval(string $unit, int $count = 1, bool $short = false): string
    {
        $name = self::value($unit);
        $plural = self::isPersian() ? $name : $name.'s';

        if ($short) {
            return $count > 1 ? self::digits($count).' '.$plural : $name;
        }

        return $count > 1
            ? __('every :count :unit', ['count' => self::digits($count), 'unit' => $plural])
            : __('per :unit', ['unit' => $name]);
    }

    /** CSS that gives Persian pages a Persian font; the @font-face only appears once the font file is installed. */
    public static function fontCss(): string
    {
        if (! self::isPersian()) {
            return '';
        }

        $face = file_exists(public_path('fonts/vazirmatn/Vazirmatn.woff2'))
            ? "@font-face{font-family:Vazirmatn;font-weight:100 900;font-display:swap;src:url('/fonts/vazirmatn/Vazirmatn.woff2') format('woff2')}"
            : '';

        return $face.'html[dir=rtl]{--font-family:Vazirmatn,Tahoma,sans-serif}html[dir=rtl] body{font-family:Vazirmatn,Tahoma,sans-serif}';
    }
}
