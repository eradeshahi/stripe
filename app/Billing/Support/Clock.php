<?php

namespace App\Billing\Support;

use App\Models\Customer;
use App\Models\TestClock;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Time for objects that live on a test clock. Everything in the domain asks now(), so "evaluating at the
 * clock's time" means pinning Carbon's now for the duration of a callback; wall() is the real time that
 * infrastructure (webhook delivery, queues) must keep using.
 *
 * It also decides which customers the billing engine looks at: normal runs ignore clock customers,
 * a clock run sees only that clock's customers (see ClockScope).
 */
final class Clock
{
    /** @var list<?CarbonInterface> the outermost entry is the real "now" to fall back to */
    private array $walls = [];

    /** @var array{0: ?string}|null [clockId] when the engine is scoped; null clock id = "no clocks" */
    private ?array $engineScope = null;

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function at(CarbonInterface $time, callable $fn): mixed
    {
        $previous = [Carbon::getTestNow(), CarbonImmutable::getTestNow()];
        $this->walls[] = $previous[0];

        $this->pin($time, $time);

        try {
            return $fn();
        } finally {
            array_pop($this->walls);
            $this->pin(...$previous);
        }
    }

    /**
     * Runs $fn at the frozen time of the customer's test clock, or at the current time when it has none.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function forCustomer(?string $customerId, callable $fn): mixed
    {
        $clockId = $customerId ? Customer::withTrashed()->whereKey($customerId)->value('test_clock_id') : null;
        $frozen = $clockId ? TestClock::query()->find($clockId)?->frozen_time : null;

        return $frozen ? $this->at($frozen, $fn) : $fn();
    }

    public function pinned(): bool
    {
        return $this->walls !== [];
    }

    public function wall(): CarbonImmutable
    {
        if ($this->walls === []) {
            return CarbonImmutable::now();
        }

        $outer = $this->walls[0];

        if ($outer instanceof CarbonInterface) {
            return CarbonImmutable::instance($outer);
        }

        $current = [Carbon::getTestNow(), CarbonImmutable::getTestNow()];
        $this->pin(null, null);

        try {
            return CarbonImmutable::now();
        } finally {
            $this->pin(...$current);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function engineScoped(?string $clockId, callable $fn): mixed
    {
        $previous = $this->engineScope;
        $this->engineScope = [$clockId];

        try {
            return $fn();
        } finally {
            $this->engineScope = $previous;
        }
    }

    /** @return array{0: ?string}|null */
    public function engineScope(): ?array
    {
        return $this->engineScope;
    }

    private function pin(mixed $mutable, mixed $immutable): void
    {
        Carbon::setTestNow($mutable);
        CarbonImmutable::setTestNow($immutable);
    }
}
