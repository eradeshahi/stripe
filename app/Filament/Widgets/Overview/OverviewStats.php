<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\MetricsSnapshots;
use App\Billing\Support\Money;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class OverviewStats extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected ?string $pollingInterval = '60s';

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $data = app(MetricsSnapshots::class)->overview($this->pageFilters['currency'] ?? null);
        $money = fn (int $amount) => Money::format($amount, $data['currency']);
        $trend = $data['mrr_trend'];
        $delta = $data['mrr'] - ($trend[count($trend) - 2]['mrr'] ?? 0);

        return [
            Stat::make('MRR', $money($data['mrr']))
                ->description(($delta >= 0 ? '+' : '-').$money(abs($delta)).' vs last month')
                ->descriptionIcon($delta >= 0 ? Heroicon::ArrowTrendingUp : Heroicon::ArrowTrendingDown)
                ->color($delta >= 0 ? 'success' : 'danger')
                ->chart(array_column($trend, 'mrr')),
            Stat::make('ARR', $money($data['arr']))->description('MRR x 12'),
            Stat::make('Active subscribers', number_format($data['active_subscribers']))
                ->description("{$data['new_subscribers']} new, {$data['churned_subscribers']} churned this month"),
            Stat::make('Churn rate', $data['churn_rate'].'%')->description('Subscribers, this month')
                ->color($data['churn_rate'] > 5 ? 'danger' : 'gray'),
            Stat::make('ARPU', $money($data['arpu']))->description('MRR per active subscriber'),
            Stat::make('Revenue collected', $money($data['revenue_30d']))->description('Paid invoices, last 30 days'),
            Stat::make('Past due', number_format($data['past_due']['subscriptions']))
                ->description($money($data['past_due']['amount']).' overdue in '.$data['past_due']['invoices'].' invoices')
                ->color($data['past_due']['subscriptions'] > 0 ? 'danger' : 'gray'),
            Stat::make('Renewals in 7 days', number_format($data['upcoming_renewals']['count']))
                ->description($money($data['upcoming_renewals']['amount']).' expected'),
        ];
    }
}
