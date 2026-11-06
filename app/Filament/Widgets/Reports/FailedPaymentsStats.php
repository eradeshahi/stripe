<?php

namespace App\Filament\Widgets\Reports;

use App\Billing\Services\ReportingService;
use App\Billing\Support\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FailedPaymentsStats extends StatsOverviewWidget
{
    use UsesReportFilters;

    protected ?string $heading = 'Failed payments and recovery';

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
            Stat::make('Failed attempts', number_format($sum('failed_attempts')))->description('Payment failures reported')
                ->chart(array_column($rows, 'failed_attempts')),
            Stat::make('Invoices in dunning', number_format($sum('invoices')))->description(Money::format($sum('amount'), $currency).' at risk')
                ->chart(array_column($rows, 'invoices')),
            Stat::make('Recovery rate', $rate)->description($sum('recovered').' recovered, '.Money::format($sum('recovered_amount'), $currency))
                ->color($resolved > 0 && $sum('recovered') / $resolved < 0.5 ? 'danger' : 'success'),
            Stat::make('Not recovered', number_format($sum('canceled') + $sum('uncollectible') + $sum('unpaid')))
                ->description($sum('canceled').' canceled, '.$sum('uncollectible').' uncollectible, '.$sum('unpaid').' unpaid; '.$sum('in_progress').' still in dunning'),
        ];
    }
}
