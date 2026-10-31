<?php

namespace App\Billing\Support;

use App\Http\Rules\Metadata;

/**
 * Helpers for partial updates: Stripe-style metadata merging and `previous_attributes` diffs.
 */
final class Patch
{
    /**
     * `metadata` semantics: null, '' or an empty object clears everything, a null/'' value removes that key, other keys merge.
     *
     * @param  array<string, mixed>|null  $current
     * @param  array<string, mixed>|string|null  $incoming
     * @return array<string, string>
     */
    public static function metadata(?array $current, array|string|null $incoming): array
    {
        if ($incoming === null || $incoming === '' || $incoming === []) {
            return [];
        }

        $merged = $current ?? [];

        foreach ($incoming as $key => $value) {
            if ($value === null || $value === '') {
                unset($merged[$key]);
            } else {
                $merged[$key] = (string) $value;
            }
        }

        return Metadata::capped($merged);
    }

    /**
     * Old values of the top-level keys that changed between two API representations.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, mixed>
     */
    public static function previous(array $before, array $after): array
    {
        $previous = [];

        foreach ($after as $key => $value) {
            if (($before[$key] ?? null) == $value) {
                continue;
            }

            if ($key === 'metadata') {
                $old = (array) ($before['metadata'] ?? []);
                $new = (array) $value;
                $changed = [];

                foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $k) {
                    if (($old[$k] ?? null) !== ($new[$k] ?? null)) {
                        $changed[$k] = $old[$k] ?? null;
                    }
                }

                $previous['metadata'] = (object) $changed;

                continue;
            }

            $previous[$key] = $before[$key] ?? null;
        }

        return $previous;
    }
}
