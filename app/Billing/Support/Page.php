<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stripe-style cursor pagination over prefixed ULID ids, newest first.
 */
final class Page
{
    /**
     * @param  Builder<Model>  $query
     * @param  class-string<JsonResource>  $resource
     * @return array{object: string, data: list<array<string, mixed>>, has_more: bool, url: string}
     */
    public static function of(Builder $query, Request $request, string $resource, ?string $url = null): array
    {
        $limit = self::limit($request);
        $after = self::cursor($request, 'starting_after');
        $before = self::cursor($request, 'ending_before');

        if ($after !== null && $before !== null) {
            throw BillingException::invalid('You may pass only one of starting_after and ending_before.', 'starting_after');
        }

        self::filterCreated($query, $request);

        $model = $query->getModel();
        $key = $model->qualifyColumn($model->getKeyName());

        if ($before !== null) {
            $query->where($key, '>', $before)->orderBy($key);
        } else {
            $query->when($after !== null, fn (Builder $q) => $q->where($key, '<', $after))->orderByDesc($key);
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        if ($before !== null) {
            $rows = $rows->reverse()->values();
        }

        return [
            'object' => 'list',
            'data' => $rows->map(fn ($row) => (new $resource($row))->resolve($request))->all(),
            'has_more' => $hasMore,
            'url' => $url ?? '/'.$request->path(),
        ];
    }

    private static function limit(Request $request): int
    {
        $limit = $request->query('limit', 10);

        if (! is_numeric($limit) || (int) $limit != $limit || $limit < 1 || $limit > 100) {
            throw BillingException::invalid('Invalid limit: it must be an integer between 1 and 100.', 'limit');
        }

        return (int) $limit;
    }

    private static function cursor(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw BillingException::invalid("Invalid {$name}.", $name);
        }

        return $value;
    }

    /** `created` accepts a timestamp or {gt,gte,lt,lte}. */
    private static function filterCreated(Builder $query, Request $request): void
    {
        $created = $request->query('created');

        if ($created === null) {
            return;
        }

        $column = $query->getModel()->qualifyColumn('created_at');
        $operators = ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

        foreach (is_array($created) ? $created : ['gte' => $created] as $op => $timestamp) {
            if (! isset($operators[$op]) || ! is_numeric($timestamp)) {
                throw BillingException::invalid('Invalid created filter.', 'created');
            }

            $query->where($column, $operators[$op], CarbonImmutable::createFromTimestampUTC((int) $timestamp));
        }
    }
}
