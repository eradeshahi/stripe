<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stripe search syntax for products and prices. Same grammar as CustomerSearch (AND/OR, negation, null,
 * metadata['k'], created comparisons) over each resource's own searchable fields.
 */
final class CatalogSearch
{
    /** kind => field => [column, substring (~) allowed] */
    private const FIELDS = [
        'product' => [
            'name' => ['name', true],
            'description' => ['description', true],
            'url' => ['url', true],
            'active' => ['active', false],
        ],
        'price' => [
            'lookup_key' => ['lookup_key', true],
            'nickname' => ['nickname', true],
            'currency' => ['currency', false],
            'product' => ['product_id', false],
            'type' => ['type', false],
            'active' => ['active', false],
        ],
    ];

    /**
     * @param  Builder<Model>  $query
     * @param  class-string<JsonResource>  $resource
     * @param  'product'|'price'  $kind
     * @return array<string, mixed>
     */
    public static function result(Builder $query, Request $request, string $resource, string $kind): array
    {
        $request->validate([
            'query' => ['required', 'string', 'max:1000'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'page' => ['nullable', 'string', 'max:64'],
        ]);

        $limit = (int) $request->query('limit', 10);
        $offset = $request->query('page') === null ? 0 : (int) base64_decode((string) $request->query('page'), true);

        // Product ids may be custom, so only created_at gives newest first.
        $query->when($kind === 'product', fn (Builder $q) => $q->orderByDesc('created_at'))->orderByDesc('id');
        self::apply($query, (string) $request->query('query'), $kind);

        $rows = $query->offset(max(0, $offset))->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        return [
            'object' => 'search_result',
            'url' => '/'.$request->path(),
            'has_more' => $hasMore,
            'next_page' => $hasMore ? base64_encode((string) ($offset + $limit)) : null,
            'data' => $rows->take($limit)->map(fn ($row) => (new $resource($row))->resolve($request))->all(),
        ];
    }

    /**
     * @param  Builder<Model>  $query
     * @param  'product'|'price'  $kind
     */
    public static function apply(Builder $query, string $expression, string $kind): void
    {
        [$clauses, $joiner] = CustomerSearch::split(trim($expression));

        if ($clauses === [] || count($clauses) > 10) {
            throw BillingException::invalid('A search query needs between 1 and 10 clauses.', 'query');
        }

        $query->where(function (Builder $group) use ($clauses, $joiner, $kind): void {
            foreach ($clauses as $clause) {
                $method = $joiner === 'OR' ? 'orWhere' : 'where';
                $group->{$method}(fn (Builder $q) => self::clause($q, $clause, $kind));
            }
        });
    }

    /** @param  Builder<Model>  $query */
    private static function clause(Builder $query, string $clause, string $kind): void
    {
        $pattern = '/^(-)?([a-z_]+|metadata\[[\'"][A-Za-z0-9_.-]{1,40}[\'"]\])\s*(>=|<=|:|~|>|<)\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|-?\d+|true|false|null)$/';

        if (preg_match($pattern, $clause, $m) !== 1) {
            throw BillingException::invalid('Invalid search clause: :clause', 'query', replace: ['clause' => $clause]);
        }

        [, $negated, $field, $operator, $raw] = $m;
        $isNull = $raw === 'null';
        $value = $isNull ? null : (in_array($raw[0], ["'", '"'], true) ? stripcslashes(substr($raw, 1, -1)) : $raw);

        $apply = function (Builder $q) use ($kind, $field, $operator, $value, $isNull): void {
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

            if (! isset(self::FIELDS[$kind][$field])) {
                throw BillingException::invalid('Unsupported search field: :field', 'query', replace: ['field' => $field]);
            }

            [$column, $substring] = self::FIELDS[$kind][$field];

            if ($field === 'active') {
                $flag = strtolower((string) $value);

                if ($isNull || $operator !== ':' || ! in_array($flag, ['true', 'false'], true)) {
                    throw BillingException::invalid("active only supports active:'true' or active:'false'.", 'query');
                }

                $q->where($column, $flag === 'true');

                return;
            }

            if ($operator === '~' && ! $substring) {
                throw BillingException::invalid(':field supports exact matches only.', 'query', replace: ['field' => $field]);
            }

            if ($field === 'type' && ! $isNull && ! in_array($value, ['one_time', 'recurring'], true)) {
                throw BillingException::invalid("type must be 'one_time' or 'recurring'.", 'query');
            }

            $isNull ? $q->whereNull($column) : self::compare($q, $column, $operator, (string) $value);
        };

        $negated === '-' ? $query->whereNot($apply) : $apply($query);
    }

    /** @param  Builder<Model>  $query */
    private static function compare(Builder $query, string $column, string $operator, string $value): void
    {
        $expression = $query->getGrammar()->wrap($column);

        match ($operator) {
            ':' => $query->whereRaw("coalesce(lower({$expression}), '') = ?", [mb_strtolower($value)]),
            '~' => mb_strlen($value) >= 3
                ? $query->whereRaw("coalesce(lower({$expression}), '') like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($value)).'%'])
                : throw BillingException::invalid('Substring searches need at least 3 characters.', 'query'),
            default => throw BillingException::invalid('Comparison operators are only supported on created.', 'query'),
        };
    }
}
