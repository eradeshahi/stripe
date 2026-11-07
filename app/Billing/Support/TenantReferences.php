<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Guards foreign keys on tenant rows: a referenced tenant object must belong to the active account + mode.
 * Checked columns: every declared BelongsTo relation to a tenant model, plus any other `*_id` column
 * holding one of our prefixed ids (prefix_<ulid>). This blocks `exists:` validation slips and services
 * that trust raw ids from another account.
 */
final class TenantReferences
{
    /** @var array<class-string, array<string, class-string<Model>>> */
    private static array $relations = [];

    /** @var array<string, class-string<Model>>|null */
    private static ?array $prefixes = null;

    // object_id: events may describe an object that was just deleted.
    private const SKIP = ['account_id', 'external_id', 'object_id'];

    public static function assert(Model $model, BillingContext $context): void
    {
        $relations = self::relationsOf($model);

        foreach ($model->getDirty() as $column => $value) {
            if (! is_string($value) || $value === '' || $column === $model->getKeyName()
                || in_array($column, self::SKIP, true) || ! str_ends_with($column, '_id')) {
                continue;
            }

            $class = $relations[$column] ?? self::classForId($value);

            if ($class === null) {
                continue;
            }

            $exists = $class::withoutGlobalScopes()
                ->whereKey($value)
                ->where('account_id', $context->accountId())
                ->where('livemode', $context->livemode())
                ->exists();

            if (! $exists) {
                throw new BillingException(
                    "No such :type: ':value'",
                    param: Str::beforeLast($column, '_id'),
                    errorCode: 'resource_missing',
                    replace: ['type' => Str::snake(class_basename($class), ' '), 'value' => $value],
                );
            }
        }
    }

    /** @return array<string, class-string<Model>> foreign key => related tenant model */
    private static function relationsOf(Model $model): array
    {
        return self::$relations[$model::class] ??= (function () use ($model): array {
            $map = [];

            foreach ((new ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $type = $method->getReturnType();

                if ($method->isStatic() || $method->getNumberOfRequiredParameters() > 0
                    || ! $type instanceof ReflectionNamedType
                    || ! is_a($type->getName(), BelongsTo::class, true)
                    || is_a($type->getName(), MorphTo::class, true)) {
                    continue;
                }

                $relation = $model->{$method->getName()}();
                $related = $relation->getRelated();

                if (self::isTenant($related::class)) {
                    $map[$relation->getForeignKeyName()] = $related::class;
                }
            }

            return $map;
        })();
    }

    /** @return class-string<Model>|null */
    private static function classForId(string $value): ?string
    {
        if (strlen($value) < 28 || $value[-27] !== '_' || ! preg_match('/^[0-9a-z]{26}$/', substr($value, -26))) {
            return null;
        }

        return self::prefixes()[substr($value, 0, -27)] ?? null;
    }

    /** @return array<string, class-string<Model>> */
    private static function prefixes(): array
    {
        if (self::$prefixes !== null) {
            return self::$prefixes;
        }

        $map = [];

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');

            if (class_exists($class) && self::isTenant($class) && defined($class.'::ID_PREFIX')) {
                $map[constant($class.'::ID_PREFIX')] = $class;
            }
        }

        return self::$prefixes = $map;
    }

    private static function isTenant(string $class): bool
    {
        return in_array(BelongsToAccount::class, class_uses_recursive($class), true);
    }
}
