<?php

namespace BillingPlatform\Sdk\Util;

use BackedEnum;
use BillingPlatform\Sdk\BillingObject;
use DateTimeInterface;
use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * Stripe-style form encoding: `address[city]=Berlin`, `items[0][price]=price_...`, `expand[0]=customer`.
 * Booleans are "true"/"false", null becomes an empty value (which unsets a field), empty arrays are omitted.
 */
final class Encoder
{
    /** @param  array<string|int, mixed>  $params */
    public static function encode(array $params): string
    {
        $pairs = [];

        foreach ($params as $key => $value) {
            self::flatten((string) $key, $value, $pairs);
        }

        return implode('&', array_map(fn (array $pair) => rawurlencode($pair[0]).'='.rawurlencode($pair[1]), $pairs));
    }

    /** @param  list<array{string, string}>  $pairs */
    private static function flatten(string $key, mixed $value, array &$pairs): void
    {
        if ($value instanceof BillingObject) {
            $value = $value->toArray();
        } elseif ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }

        if (is_array($value)) {
            foreach ($value as $childKey => $child) {
                self::flatten("{$key}[{$childKey}]", $child, $pairs);
            }

            return;
        }

        $pairs[] = [$key, self::scalar($key, $value)];
    }

    private static function scalar(string $key, mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => rtrim(rtrim(number_format($value, 12, '.', ''), '0'), '.'),
            is_string($value) => $value,
            $value instanceof DateTimeInterface => (string) $value->getTimestamp(),
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof Stringable => (string) $value,
            default => throw new InvalidArgumentException("Parameter {$key} has an unsupported type: ".get_debug_type($value).'.'),
        };
    }
}
