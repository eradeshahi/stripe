<?php

namespace App\Http\Rules;

use App\Billing\Support\Countries;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A two-letter ISO 3166-1 country code; any case is accepted and callers store it uppercased (Countries::normalize). */
class CountryCode implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Countries::valid($value)) {
            $fail('The :attribute must be a valid two-letter ISO 3166-1 country code.');
        }
    }
}
