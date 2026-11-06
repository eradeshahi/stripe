<?php

namespace App\Filament\Widgets\Reports;

use App\Billing\Services\ReportingService;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FailedPaymentsStats extends StatsOverviewWidget
{
    use UsesReportFilters;

    protected function getHeading(): ?string
    {
        return __('Failed payments and recovery');
    }

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        [$from, $to] = $this->reportRange();
        $currency = $this->reportCurrency();
        $rows = app(ReportingService::class)->failedPayments($from, $to, $currency);
        $sum = fn (string $field) => array_sum(array_column($rows, $field));
        $resolved = $sum('invoices') - $sum('in_progress');
        $rate = $resolved > 0 ? round($sum('recovered') / $resolved * 100, 1).'%' : '-';

        return [
            Stat::make(__('Failed attempts'), number_format($sum('failed_attempts')))->description(__('Payment failures reported'))
                ->chart(array_column($rows, 'failed_attempts')),
            Stat::make(__('Invoices in dunning'), number_format($sum('invoices')))->description(__(':amount at risk', ['amount' => Money::format($sum('amount'), $currency)]))
                ->chart(array_column($rows, 'invoices')),
            Stat::make(__('Recovery rate'), $rate)->description(__(':count recovered, :amount', ['count' => Locale::digits($sum('recovered')), 'amount' => Money::format($sum('recovered_amount'), $currency)]))
                ->color($resolved > 0 && $sum('recovered') / $resolved < 0.5 ? 'danger' : 'success'),
            Stat::make(__('Not recovered'), number_format($sum('canceled') + $sum('uncollectible') + $sum('unpaid')))
                ->description(__(':canceled canceled, :uncollectible uncollectible, :unpaid unpaid; :dunning still in dunning', ['canceled' => Locale::digits($sum('canceled')), 'uncollectible' => Locale::digits($sum('uncollectible')), 'unpaid' => Locale::digits($sum('unpaid')), 'dunning' => Locale::digits($sum('in_progress'))])),
        ];
    }
}
