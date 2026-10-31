<?php

namespace App\Console\OpenApi;

use stdClass;

/**
 * Deterministic YAML emitter for the OpenAPI document: block style, with short scalar-only maps and lists in flow
 * style. Arrays that are lists become sequences; an empty stdClass is an empty map.
 */
final class Yaml
{
    private const WIDTH = 120;

    public static function dump(array $data, string $header = ''): string
    {
        return $header.implode("\n", self::mapLines($data, 0))."\n";
    }

    /** @return list<string> */
    private static function mapLines(array $map, int $indent): array
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];

        foreach ($map as $key => $value) {
            $prefix = $pad.self::key((string) $key).':';
            array_push($lines, ...self::valueLines($prefix, $value, $indent));
        }

        return $lines;
    }

    /** @return list<string> */
    private static function valueLines(string $prefix, mixed $value, int $indent): array
    {
        $flow = self::flow($value);

        if ($flow !== null && strlen($prefix) + 1 + strlen($flow) <= self::WIDTH) {
            return [$prefix.' '.$flow];
        }

        if (is_string($value) && str_contains($value, "\n")) {
            if (str_starts_with($value, ' ') || str_ends_with($value, "\n")) {
                return [$prefix.' '.json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            }

            $pad = str_repeat(' ', $indent + 2);

            return [$prefix.' |-', ...array_map(fn ($line) => $line === '' ? '' : $pad.$line, explode("\n", $value))];
        }

        if (! is_array($value)) {
            return [$prefix.' '.self::scalar($value, false)];
        }

        return array_is_list($value)
            ? [$prefix, ...self::listLines($value, $indent + 2)]
            : [$prefix, ...self::mapLines($value, $indent + 2)];
    }

    /** @return list<string> */
    private static function listLines(array $list, int $indent): array
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];

        foreach ($list as $item) {
            $flow = self::flow($item);

            if ($flow !== null && $indent + 2 + strlen($flow) <= self::WIDTH) {
                $lines[] = $pad.'- '.$flow;
            } elseif (is_array($item) && ! array_is_list($item)) {
                $nested = self::mapLines($item, $indent + 2);
                $nested[0] = $pad.'- '.substr($nested[0], $indent + 2);
                array_push($lines, ...$nested);
            } elseif (is_array($item)) {
                $lines[] = $pad.'-';
                array_push($lines, ...self::listLines($item, $indent + 2));
            } else {
                array_push($lines, ...self::valueLines($pad.'-', $item, $indent));
            }
        }

        return $lines;
    }

    /** Flow form for scalars, empty collections and collections of plain scalars; null when block style is needed. */
    private static function flow(mixed $value): ?string
    {
        if ($value instanceof stdClass) {
            return '{}';
        }

        if (! is_array($value)) {
            return is_string($value) && str_contains($value, "\n") ? null : self::scalar($value, false);
        }

        if ($value === []) {
            return '[]';
        }

        $parts = [];

        foreach ($value as $key => $item) {
            if (is_array($item) || $item instanceof stdClass || (is_string($item) && str_contains($item, "\n"))) {
                return null;
            }

            $parts[] = array_is_list($value) ? self::scalar($item, true) : self::key((string) $key, true).': '.self::scalar($item, true);
        }

        return array_is_list($value) ? '['.implode(', ', $parts).']' : '{'.implode(', ', $parts).'}';
    }

    private static function key(string $key, bool $inFlow = false): string
    {
        return self::plain($key, $inFlow) ? $key : self::quote($key);
    }

    private static function scalar(mixed $value, bool $inFlow): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) || is_float($value) => (string) $value,
            self::plain((string) $value, $inFlow) => (string) $value,
            default => self::quote((string) $value),
        };
    }

    private static function plain(string $value, bool $inFlow): bool
    {
        return $value !== ''
            && preg_match('~^[A-Za-z_$/][A-Za-z0-9_ .,()/$+-]*$~', $value) === 1
            && ! preg_match('~^(null|true|false|yes|no|on|off|y|n)$~i', $value)
            && ! str_ends_with($value, ' ')
            && ! ($inFlow && str_contains($value, ','));
    }

    private static function quote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
