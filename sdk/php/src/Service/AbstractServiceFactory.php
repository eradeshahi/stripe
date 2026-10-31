<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingClient;
use OutOfBoundsException;

/** Lazily builds the services (and nested factories such as `checkout`) named in `$classMap`. */
abstract class AbstractServiceFactory
{
    /** @var array<string, class-string> */
    protected array $classMap = [];

    /** @var array<string, object> */
    private array $instances = [];

    public function __construct(protected readonly BillingClient $client) {}

    public function __get(string $name): object
    {
        $class = $this->classMap[$name] ?? throw new OutOfBoundsException('Unknown service: '.static::class.'::$'.$name);

        return $this->instances[$name] ??= new $class($this->client);
    }

    public function __isset(string $name): bool
    {
        return isset($this->classMap[$name]);
    }
}
