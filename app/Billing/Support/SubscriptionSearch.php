<?php

namespace App\Billing\Support;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stripe search syntax for subscriptions. Same grammar as CustomerSearch (AND/OR, negation, null, metadata['k'],
 * created comparisons) over status, customer, collection_method, price, currency and description.
 */
final class SubscriptionSearch
{
    /** field => [column, substring (~) allowed] */
    private const FIELDS = [
        'status' => ['status', false],
        'customer' => ['customer_id', false],
        'collection_method' => ['collection_method', false],
        'currency' => ['currency', false],
        'description' => ['description', true],
        'price' => ['price', false],
    ];

    /**
     * @param  Builder<Subscription>  $query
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

    /** @param  Builder<Subscription>  $query */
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

    /** @param  Builder<Subscription>  $query */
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

            if ($field === 'created') {
                if ($isNull || ! Timestamp::isValid($value) || $operator === '~') {
                    throw BillingException::invalid('created supports numeric comparisons only.', 'query');
                }

                $q->where('created_at', $operator === ':' ? '=' : $operator, CarbonImmutable::createFromTimestampUTC((int) $value));

                return;
            }

            if (! isset(self::FIELDS[$field])) {
                throw BillingException::invalid('Unsupported search field: :field', 'query', replace: ['field' => $field]);
            }

            [$column, $substring] = self::FIELDS[$field];

            if ($operator === '~' && ! $substring) {
                throw BillingException::invalid(':field supports exact matches only.', 'query', replace: ['field' => $field]);
            }

            if (! $isNull && $field === 'status' && SubscriptionStatus::tryFrom(strtolower((string) $value)) === null) {
                throw BillingException::invalid('Invalid status: :value', 'query', replace: ['value' => $value]);
            }

            if (! $isNull && $field === 'collection_method' && CollectionMethod::tryFrom(strtolower((string) $value)) === null) {
                throw BillingException::invalid('Invalid collection_method: :value', 'query', replace: ['value' => $value]);
            }

            if ($field === 'price') {
                $isNull || $operator !== ':'
                    ? throw BillingException::invalid('price supports price:\'price_id\' only.', 'query')
                    : $q->whereHas('items', fn (Builder $i) => $i->where('price_id', $value));

                return;
            }

            $isNull ? $q->whereNull($column) : self::compare($q, $column, $operator, (string) $value, $substring);
        };

        $negated === '-' ? $query->whereNot($apply) : $apply($query);
    }

    /** @param  Builder<Subscription>  $query */
    private static function compare(Builder $query, string $column, string $operator, string $value, bool $substring): void
    {
        $expression = $query->getGrammar()->wrap($column);

        match ($operator) {
            ':' => $query->whereRaw("lower({$expression}) = ?", [mb_strtolower($value)]),
            '~' => mb_strlen($value) >= 3 && $substring
                ? $query->whereRaw("lower({$expression}) like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($value)).'%'])
                : throw BillingException::invalid('Substring searches need at least 3 characters.', 'query'),
            default => throw BillingException::invalid('Comparison operators are only supported on created.', 'query'),
        };
    }
}
