<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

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
    public static function of(Builder $query, Request $request, string $resource, ?string $url = null, bool $byCreated = false): array
    {
        $limit = self::limit($request);
        $after = self::cursor($query, $request, 'starting_after');
        $before = self::cursor($query, $request, 'ending_before');

        if ($after !== null && $before !== null) {
            throw BillingException::invalid('You may pass only one of starting_after and ending_before.', 'starting_after');
        }

        self::filterCreated($query, $request);

        $model = $query->getModel();
        $key = $model->qualifyColumn($model->getKeyName());
        $created = $model->qualifyColumn('created_at');
        $direction = $before !== null ? 'asc' : 'desc';

        // Lists whose ids may be custom (not time-ordered ULIDs) seek on (created_at, id) instead of the id alone.
        if ($cursor = $before ?? $after) {
            $op = $before !== null ? '>' : '<';

            $query->where(fn (Builder $q) => $byCreated
                ? $q->where($created, $op, $cursor->getRawOriginal('created_at'))
                    ->orWhere(fn (Builder $q) => $q->where($created, $cursor->getRawOriginal('created_at'))->where($key, $op, $cursor->getKey()))
                : $q->where($key, $op, $cursor->getKey()));
        }

        $query->when($byCreated, fn (Builder $q) => $q->orderBy($created, $direction))->orderBy($key, $direction);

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

    /** The cursor must be an object of this list's type that the caller can see. */
    private static function cursor(Builder $query, Request $request, string $name): ?Model
    {
        $value = $request->query($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw BillingException::invalid('Invalid :name.', $name, replace: ['name' => $name]);
        }

        $model = $query->getModel();
        $type = Str::snake(class_basename($model), ' ');

        return $model->newQuery()->withoutGlobalScope(SoftDeletingScope::class)->whereKey($value)->first()
            ?? throw new BillingException("No such :type: ':value'", param: $name, errorCode: 'resource_missing', replace: ['type' => $type, 'value' => $value]);
    }

    /** A scalar list filter: null when absent, a 400 when sent as an array. */
    public static function filter(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        if ($value !== null && ! is_string($value)) {
            throw BillingException::invalid('Invalid :name: it must be a string.', $name, replace: ['name' => $name]);
        }

        return $value === '' ? null : $value;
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
            if (! isset($operators[$op]) || ! Timestamp::isValid($timestamp)) {
                throw BillingException::invalid('Invalid created filter.', 'created');
            }

            $query->where($column, $operators[$op], CarbonImmutable::createFromTimestampUTC((int) $timestamp));
        }
    }
}
