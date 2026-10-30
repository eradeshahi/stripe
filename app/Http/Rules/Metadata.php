<?php

namespace App\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Stripe metadata limits: 50 keys, key <= 40 chars, string value <= 500 chars. */
class Metadata implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || array_is_list($value) && $value !== []) {
            $fail('The :attribute must be a set of key-value pairs.');

            return;
        }

        if (count($value) > 50) {
            $fail('The :attribute may have at most 50 keys.');
        }

        foreach ($value as $key => $item) {
            if (strlen((string) $key) > 40 || ! is_scalar($item) && $item !== null || strlen((string) $item) > 500) {
                $fail('Metadata keys are limited to 40 characters and values to 500 characters.');

                return;
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, string>
     */
    public static function normalize(?array $metadata): array
    {
        return array_map('strval', array_filter($metadata ?? [], fn ($v) => $v !== null && $v !== ''));
    }
}
