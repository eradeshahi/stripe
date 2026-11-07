<?php

namespace App\Billing\Support;

/**
 * A pricing table's custom colors as CSS custom properties. Only `#rrggbb` values ever reach the page (validated on
 * save and checked again here), so nothing stored can inject CSS. Text colors follow the luminance of what they sit on.
 */
final class PricingTableTheme
{
    public const HEX = '/^#[0-9a-f]{6}$/';

    /** @param  array<string, mixed>|null  $appearance  {primary_color, background_color} */
    public static function css(?array $appearance): string
    {
        $vars = [];
        $background = self::color($appearance['background_color'] ?? null);
        $primary = self::color($appearance['primary_color'] ?? null);

        if ($background !== null) {
            $dark = ! self::light($background);
            $vars += [
                '--bg' => $background,
                '--card' => $dark ? "color-mix(in srgb, {$background}, #ffffff 8%)" : '#ffffff',
                '--text' => $dark ? '#f3f4f6' : '#1f2933',
                '--muted' => $dark ? '#9ca3af' : '#52606d',
                '--line' => $dark ? "color-mix(in srgb, {$background}, #ffffff 20%)" : "color-mix(in srgb, {$background}, #000000 12%)",
            ];
        }

        if ($primary !== null) {
            $vars += [
                '--accent' => $primary,
                '--accent-text' => self::light($primary) ? '#111827' : '#ffffff',
                '--soft' => 'color-mix(in srgb, var(--accent) 12%, var(--card))',
            ];
        }

        if ($vars === []) {
            return '';
        }

        return ':root { '.implode(' ', array_map(fn (string $name, string $value) => "{$name}: {$value};", array_keys($vars), $vars)).' }';
    }

    public static function color(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::HEX, $value = strtolower($value)) ? $value : null;
    }

    /** WCAG relative luminance above the point where dark text contrasts better than white. */
    private static function light(string $hex): bool
    {
        $channel = function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        $luminance = 0.2126 * $channel(substr($hex, 1, 2)) + 0.7152 * $channel(substr($hex, 3, 2)) + 0.0722 * $channel(substr($hex, 5, 2));

        return $luminance > 0.179;
    }
}
