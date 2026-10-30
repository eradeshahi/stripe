<?php

namespace App\Billing\Support;

use Carbon\CarbonImmutable;

final readonly class Period
{
    public function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {}

    public function seconds(): int
    {
        return max(1, (int) $this->start->diffInSeconds($this->end));
    }

    /**
     * Share of this period that is left from $at onwards, between 0 and 1.
     */
    public function remainingFraction(CarbonImmutable $at): float
    {
        $remaining = (int) $at->diffInSeconds($this->end, false);

        return max(0, min(1, $remaining / $this->seconds()));
    }
}
