<?php

namespace App\Filament\Widgets\Reports;

use App\Billing\Services\MetricsService;
use App\Billing\Support\Money;
use Carbon\CarbonImmutable;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** The date range and currency chosen on the Reports page. Defaults: the last 12 months, the busiest currency. */
trait UsesReportFilters
{
    use InteractsWithPageFilters;

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    protected function reportRange(): array
    {
        $parse = fn (?string $date) => $date ? CarbonImmutable::parse($date, 'UTC') : null;

        $to = ($parse($this->pageFilters['until'] ?? null) ?? CarbonImmutable::now()->utc())->endOfDay();
        $from = ($parse($this->pageFilters['from'] ?? null) ?? $to->startOfMonth()->subMonthsNoOverflow(11))->startOfDay();

        return $from > $to ? [$to->startOfDay(), $from->endOfDay()] : [$from, $to];
    }

    protected function reportCurrency(): string
    {
        return app(MetricsService::class)->resolveCurrency($this->pageFilters['currency'] ?? null);
    }

    protected function major(int $minor, string $currency): float
    {
        return $minor / (10 ** Money::digits($currency));
    }

    protected function monthLabel(string $month): string
    {
        return CarbonImmutable::createFromFormat('Y-m-d', $month.'-01', 'UTC')->format('M Y');
    }
}
