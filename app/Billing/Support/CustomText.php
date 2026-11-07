<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;

/**
 * Stripe's custom_text: `{submit, after_submit: {message}}` shown on the hosted checkout, rendered escaped.
 * shipping_address and terms_of_service_acceptance belong to features this platform has no page for, so they are refused.
 */
final class CustomText
{
    public const PARTS = ['submit', 'after_submit'];

    private const UNSUPPORTED = ['shipping_address', 'terms_of_service_acceptance'];

    public const MAX = 1200;

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'custom_text' => ['nullable', 'array'],
            'custom_text.*' => ['nullable', 'array'],
            'custom_text.*.message' => ['nullable', 'string', 'max:'.self::MAX],
        ];
    }

    /**
     * Form bodies unset a part with an empty string (`custom_text[submit]=`); an unsupported part is refused.
     *
     * @return array<string, mixed>|null
     */
    public static function prepare(mixed $input): mixed
    {
        if (! is_array($input)) {
            return $input === '' ? array_fill_keys(self::PARTS, ['message' => null]) : $input;
        }

        foreach ($input as $part => $value) {
            if (in_array($part, self::UNSUPPORTED, true)) {
                throw new BillingException('custom_text[:part] is not supported: this platform has no such page.', param: "custom_text[{$part}]", errorCode: 'parameter_unsupported', replace: ['part' => $part]);
            }

            if (! in_array($part, self::PARTS, true)) {
                throw new BillingException('Received unknown parameter: custom_text[:part]', param: "custom_text[{$part}]", errorCode: 'parameter_unknown', replace: ['part' => $part]);
            }

            if ($value === '' || $value === null) {
                $input[$part] = ['message' => null];
            }
        }

        return $input;
    }

    /**
     * Stored form: only the parts that have a message.
     *
     * @param  array<string, mixed>|null  $current
     * @param  array<string, mixed>  $changes  validated input; a part with an empty message is removed
     * @return array<string, array{message: string}>|null
     */
    public static function merge(?array $current, array $changes): ?array
    {
        $merged = $current ?? [];

        foreach (self::PARTS as $part) {
            if (! array_key_exists($part, $changes)) {
                continue;
            }

            $message = $changes[$part]['message'] ?? null;
            $message === null || $message === '' ? $merged = array_diff_key($merged, [$part => 1]) : $merged[$part] = ['message' => $message];
        }

        return $merged ?: null;
    }

    /** @return array<string, array{message: string}|null> Stripe lists every part, null when unset */
    public static function resource(?array $stored): array
    {
        return [
            'after_submit' => $stored['after_submit'] ?? null,
            'shipping_address' => null,
            'submit' => $stored['submit'] ?? null,
            'terms_of_service_acceptance' => null,
        ];
    }
}
