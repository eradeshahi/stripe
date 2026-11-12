<?php

namespace App\Billing\Support;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Exceptions\BillingException;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Stripe search syntax for invoices, the CustomerSearch grammar over Stripe's invoice fields; total also compares. */
final class InvoiceSearch
{
    /** field => [column, substring (~) allowed] */
    private const FIELDS = [
        'status' => ['status', false],
        'customer' => ['customer_id', false],
        'subscription' => ['subscription_id', false],
        'currency' => ['currency', false],
        'number' => ['number', true],
    ];

    /**
     * @param  Builder<Invoice>  $query
     * @param  class-string<JsonResource>  $resource
     * @return array<string, mixed>
     */
    public static function result(Builder $query, Request $request, string $resource): array
    {
        $request->validate([
            'query' => ['required', 'string', 'max:1000'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'page' => ['nullable', 'string', 'max:64'],
        ]);

        $limit = (int) $request->query('limit', 10);
        $offset = $request->query('page') === null ? 0 : (int) base64_decode((string) $request->query('page'), true);

        self::apply($query->orderByDesc('id'), (string) $request->query('query'));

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

    /** @param  Builder<Invoice>  $query */
    public static function apply(Builder $query, string $expression): void
    {
        [$clauses, $joiner] = CustomerSearch::split(trim($expression));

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

    /** @param  Builder<Invoice>  $query */
    private static function clause(Builder $query, string $clause): void
    {
        $pattern = '/^(-)?([a-z_]+|metadata\[[\'"][A-Za-z0-9_.-]{1,40}[\'"]\])\s*(>=|<=|:|~|>|<)\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|-?\d+|null)$/';

        if (preg_match($pattern, $clause, $m) !== 1) {
            throw BillingException::invalid('Invalid search clause: :clause', 'query', replace: ['clause' => $clause]);
        }

        [, $negated, $field, $operator, $raw] = $m;
        $isNull = $raw === 'null';
        $value = $isNull ? null : (in_array($raw[0], ["'", '"'], true) ? stripcslashes(substr($raw, 1, -1)) : $raw);

        $apply = function (Builder $q) use ($field, $operator, $value, $isNull): void {
            if (str_starts_with($field, 'metadata[')) {
                $column = 'metadata->'.substr($field, 10, -2);
                $isNull ? $q->whereNull($column) : self::compare($q, $column, $operator, (string) $value, true);

                return;
            }

            if ($field === 'created' || $field === 'total') {
                if ($isNull || $operator === '~' || ($field === 'created' ? ! Timestamp::isValid($value) : ! preg_match('/^-?\d{1,16}$/', (string) $value))) {
                    throw BillingException::invalid(':field supports numeric comparisons only.', 'query', replace: ['field' => $field]);
                }

                $q->where($field === 'created' ? 'created_at' : 'total', $operator === ':' ? '=' : $operator,
                    $field === 'created' ? CarbonImmutable::createFromTimestampUTC((int) $value) : (int) $value);

                return;
            }

            if (! isset(self::FIELDS[$field])) {
                throw BillingException::invalid('Unsupported search field: :field', 'query', replace: ['field' => $field]);
            }

            [$column, $substring] = self::FIELDS[$field];

            if ($operator === '~' && ! $substring) {
                throw BillingException::invalid(':field supports exact matches only.', 'query', replace: ['field' => $field]);
            }

            if (! $isNull && $field === 'status' && InvoiceStatus::tryFrom(strtolower((string) $value)) === null) {
                throw BillingException::invalid('Invalid status: :value', 'query', replace: ['value' => $value]);
            }

            $isNull ? $q->whereNull($column) : self::compare($q, $column, $operator, (string) $value, $substring);
        };

        $negated === '-' ? $query->whereNot($apply) : $apply($query);
    }

    /** @param  Builder<Invoice>  $query */
    private static function compare(Builder $query, string $column, string $operator, string $value, bool $substring): void
    {
        $expression = $query->getGrammar()->wrap($column);

        match ($operator) {
            ':' => $query->whereRaw("lower({$expression}) = ?", [mb_strtolower($value)]),
            '~' => mb_strlen($value) >= 3 && $substring
                ? $query->whereRaw("lower({$expression}) like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($value)).'%'])
                : throw BillingException::invalid('Substring searches need at least 3 characters.', 'query'),
            default => throw BillingException::invalid('Comparison operators are only supported on created and total.', 'query'),
        };
    }
}
