<?php

namespace BillingPlatform\Sdk;

use ArrayAccess;
use BadMethodCallException;
use BillingPlatform\Sdk\Transport\HttpResponse;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Stringable;
use Traversable;

/**
 * A read-only API object: `$customer->email`, `$customer['email']`. Nested objects and list objects are
 * hydrated recursively; `toArray()` gives plain arrays back.
 *
 * @implements ArrayAccess<string, mixed>
 * @implements IteratorAggregate<string, mixed>
 */
class BillingObject implements ArrayAccess, Countable, IteratorAggregate, JsonSerializable, Stringable
{
    /** @var array<string, mixed> */
    protected array $values = [];

    protected ?HttpResponse $lastResponse = null;

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $opts  request options nested lists reuse when they fetch more pages
     */
    public static function constructFrom(array $values, ?BillingClient $client = null, ?HttpResponse $response = null, array $opts = []): self
    {
        $object = match ($values['object'] ?? null) {
            'list', 'search_result' => new ListObject,
            default => new BillingObject,
        };

        foreach ($values as $key => $value) {
            $object->values[$key] = self::hydrate($value, $client, $opts);
        }

        $object->lastResponse = $response;

        if ($object instanceof ListObject) {
            $object->bind($client, $opts);
        }

        return $object;
    }

    /**
     * Hydrates a JSON body decoded with objects (`json_decode($body)`), so an empty `{}` such as blank metadata
     * stays an object and `[]` stays a list.
     *
     * @param  array<string, mixed>  $opts
     */
    public static function constructFromJson(object $decoded, ?BillingClient $client = null, ?HttpResponse $response = null, array $opts = []): self
    {
        return self::constructFrom(get_object_vars($decoded), $client, $response, $opts);
    }

    /** @param  array<string, mixed>  $opts */
    private static function hydrate(mixed $value, ?BillingClient $client, array $opts): mixed
    {
        if ($value instanceof \stdClass) {
            return self::constructFromJson($value, $client, null, $opts);
        }

        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item) => self::hydrate($item, $client, $opts), $value);
        }

        return self::constructFrom($value, $client, null, $opts);
    }

    public function getLastResponse(): ?HttpResponse
    {
        return $this->lastResponse;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->values);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_map(fn ($value) => self::dehydrate($value), $this->values);
    }

    private static function dehydrate(mixed $value): mixed
    {
        if ($value instanceof self) {
            return $value->toArray();
        }

        return is_array($value) ? array_map(fn ($item) => self::dehydrate($item), $value) : $value;
    }

    /** Nested objects serialize themselves, so an empty one is `{}` at any depth. */
    public function jsonSerialize(): mixed
    {
        return $this->values === [] ? new \stdClass : $this->values;
    }

    public function toJson(int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES): string
    {
        return json_encode($this, $flags | JSON_THROW_ON_ERROR);
    }

    public function __toString(): string
    {
        return $this->toJson();
    }

    public function __get(string $name): mixed
    {
        return $this->values[$name] ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->values[$name]);
    }

    public function __set(string $name, mixed $value): never
    {
        throw new BadMethodCallException('API objects are read-only.');
    }

    public function __unset(string $name): never
    {
        throw new BadMethodCallException('API objects are read-only.');
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->values[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->values[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new BadMethodCallException('API objects are read-only.');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new BadMethodCallException('API objects are read-only.');
    }

    public function count(): int
    {
        return count($this->values);
    }

    public function getIterator(): Traversable
    {
        yield from $this->values;
    }
}
