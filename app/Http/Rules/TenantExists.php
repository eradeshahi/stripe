<?php

namespace App\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Use instead of `exists:` for ids of tenant objects: `exists:` queries the table directly and would accept
 * another account's id. This goes through the model, so the account + mode scope applies.
 */
class TenantExists implements ValidationRule
{
    /** @param  class-string<Model>  $model */
    public function __construct(private readonly string $model) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->model::query()->whereKey($value)->exists()) {
            $fail('No such '.Str::snake(class_basename($this->model), ' ').": '".(is_scalar($value) ? $value : '')."'");
        }
    }
}
