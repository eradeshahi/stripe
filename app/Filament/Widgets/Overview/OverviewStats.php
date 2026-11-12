<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\MetricsSnapshots;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class OverviewStats extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected ?string $pollingInterval = '60s';

    protected function getHeading(): ?string
    {
        return __('Your overview');
    }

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
            Stat::make(__('MRR'), $money($data['mrr']))
                ->description(__(':amount vs last month', ['amount' => ($delta >= 0 ? '+' : '-').$money(abs($delta))]))
                ->descriptionIcon($delta >= 0 ? Heroicon::ArrowTrendingUp : Heroicon::ArrowTrendingDown)
                ->color($delta >= 0 ? 'success' : 'danger')
                ->chart(array_column($trend, 'mrr')),
            Stat::make(__('ARR'), $money($data['arr']))->description(__('MRR x 12')),
            Stat::make(__('Active subscribers'), Locale::number($data['active_subscribers']))
                ->description(__(':new new, :churned churned this month', ['new' => Locale::digits($data['new_subscribers']), 'churned' => Locale::digits($data['churned_subscribers'])])),
            Stat::make(__('Churn rate'), Locale::digits($data['churn_rate']).'%')->description(__('Subscribers, this month'))
                ->color($data['churn_rate'] > 5 ? 'danger' : 'gray'),
            Stat::make(__('ARPU'), $money($data['arpu']))->description(__('MRR per active subscriber')),
            Stat::make(__('Revenue collected'), $money($data['revenue_30d']))->description(__('Paid invoices, last 30 days')),
            Stat::make(__('Past due'), Locale::number($data['past_due']['subscriptions']))
                ->description(__(':amount overdue in :count invoices', ['amount' => $money($data['past_due']['amount']), 'count' => Locale::digits($data['past_due']['invoices'])]))
                ->color($data['past_due']['subscriptions'] > 0 ? 'danger' : 'gray'),
            Stat::make(__('Renewals in 7 days'), Locale::number($data['upcoming_renewals']['count']))
                ->description(__(':amount expected', ['amount' => $money($data['upcoming_renewals']['amount'])])),
        ];
    }
}
