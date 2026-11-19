<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stripe search syntax for customers: field:'v' (exact), field~'sub' (contains), > >= < <= on created,
 * metadata['k']:'v', -field:'v', field:null; clauses joined by AND or OR (not both), at most 10.
 */
final class CustomerSearch
{
    private const TEXT = ['email', 'name', 'phone', 'external_id'];

    private const MAX_OFFSET = 10000;

    /** @param  Builder<Customer>  $query */
    public static function apply(Builder $query, string $expression): void
    {
        [$clauses, $joiner] = self::split(trim($expression));

        if ($clauses === [] || count($clauses) > 10) {
            throw BillingException::invalid('A search query needs between 1 and 10 clauses.', 'query');
        }

        $query->where(function (Builder $group) use ($clauses, $joiner): void {
            foreach ($clauses as $clause) {
                $method = $joiner === 'OR' ? 'orWhere' : 'where';
                $group->{$method}(fn (Builder $q) => self::clause($q, $clause));
            }
        });
    }

    /** The `page` cursor of every search endpoint; deep offsets are refused, as each one scans the skipped rows. */
    public static function offset(?string $page): int
    {
        if ($page === null) {
            return 0;
        }

        $decoded = base64_decode($page, true);

        if ($decoded === false || ! ctype_digit($decoded) || (int) $decoded > self::MAX_OFFSET) {
            throw BillingException::invalid('Invalid page cursor.', 'page');
        }

        return (int) $decoded;
    }

    /** @return array{list<string>, string} */
    public static function split(string $expression): array
    {
        $parts = [];
        $joiners = [];
        $current = '';
        $quote = null;
        $length = strlen($expression);

        for ($i = 0; $i < $length; $i++) {
            $char = $expression[$i];

            if ($quote !== null) {
                $current .= $char;

                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $expression[++$i];
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif (preg_match('/\G\s+(AND|OR)\s+/', $expression, $m, 0, $i) === 1) {
                $parts[] = $current;
                $joiners[] = $m[1];
                $current = '';
                $i += strlen($m[0]) - 1;

                continue;
            }

            $current .= $char;
        }

        $parts[] = $current;

        if (count(array_unique($joiners)) > 1) {
            throw BillingException::invalid('Search queries cannot mix AND and OR.', 'query');
        }

        return [array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== '')), $joiners[0] ?? 'AND'];
    }

    /** @param  Builder<Customer>  $query */
    private static function clause(Builder $query, string $clause): void
    {
        $pattern = '/^(-)?([a-z_]+|metadata\[[\'"][A-Za-z0-9_.-]{1,40}[\'"]\])\s*(>=|<=|:|~|>|<)\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|-?\d+|null)$/';

        if (preg_match($pattern, $clause, $m) !== 1) {
            throw BillingException::invalid('Invalid search clause: :clause', 'query', replace: ['clause' => $clause]);
        }

        [, $negated, $field, $operator, $raw] = $m;
        $isNull = $raw === 'null';
        $value = $isNull ? null : (in_array($raw[0], ["'", '"'], true) ? preg_replace('/\\\\(.)/s', '$1', substr($raw, 1, -1)) : $raw);

        $apply = function (Builder $q) use ($field, $operator, $value, $isNull): void {
            if (str_starts_with($field, 'metadata[')) {
                $column = 'metadata->'.substr($field, 10, -2);
                $isNull ? $q->whereNull($column) : self::compare($q, $column, $operator, (string) $value);

                return;
            }

            if ($field === 'created') {
                if ($isNull || ! Timestamp::isValid($value) || $operator === '~') {
                    throw BillingException::invalid('created supports numeric comparisons only.', 'query');
                }

                $q->where('created_at', $operator === ':' ? '=' : $operator, CarbonImmutable::createFromTimestampUTC((int) $value));

                return;
            }

            if (! in_array($field, self::TEXT, true)) {
                throw BillingException::invalid('Unsupported search field: :field', 'query', replace: ['field' => $field]);
            }

            $isNull ? $q->whereNull($field) : self::compare($q, $field, $operator, (string) $value);
        };

        $negated === '-' ? $query->whereNot($apply) : $apply($query);
    }

    /** @param  Builder<Customer>  $query */
    private static function compare(Builder $query, string $column, string $operator, string $value): void
    {
        $expression = $query->getGrammar()->wrap($column);

        match ($operator) {
            ':' => $query->whereRaw("lower({$expression}) = ?", [mb_strtolower($value)]),
            '~' => mb_strlen($value) >= 3
                ? $query->whereRaw("lower({$expression}) like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($value)).'%'])
                : throw BillingException::invalid('Substring searches need at least 3 characters.', 'query'),
            default => throw BillingException::invalid('Comparison operators are only supported on created.', 'query'),
        };
    }
}
