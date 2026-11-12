<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Services\MetricsService;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Today so far (in the account's time zone) against yesterday up to the same time, as on Stripe's home page. */
class TodayStats extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected ?string $pollingInterval = '60s';

    protected function getHeading(): ?string
    {
        return __('Today');
    }

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $currency = app(MetricsService::class)->resolveCurrency($this->pageFilters['currency'] ?? null);
        $now = CarbonImmutable::now();
        $today = $now->setTimezone(Locale::timezone())->startOfDay()->setTimezone(config('app.timezone'));
        $periods = ['today' => [$today, $now], 'yesterday' => [$today->subDay(), $now->subDay()]];

        $gross = fn (array $range) => (int) Invoice::query()->where('status', InvoiceStatus::Paid)->where('currency', $currency)
            ->whereBetween('paid_at', $range)->sum('amount_paid');
        $payments = fn (PaymentStatus $status, array $range) => Payment::query()->where('status', $status)->whereBetween('created_at', $range)->count();
        $customers = fn (array $range) => Customer::query()->whereBetween('created_at', $range)->count();
        $yesterday = fn (string $value) => __('Yesterday: :value', ['value' => $value]);

        $failed = $payments(PaymentStatus::Failed, $periods['today']);

        return [
            Stat::make(__('Gross volume'), Money::format($gross($periods['today']), $currency))
                ->description($yesterday(Money::format($gross($periods['yesterday']), $currency))),
            Stat::make(__('Successful payments'), Locale::number($payments(PaymentStatus::Succeeded, $periods['today'])))
                ->description($yesterday(Locale::number($payments(PaymentStatus::Succeeded, $periods['yesterday'])))),
            Stat::make(__('Failed payments'), Locale::number($failed))
                ->description($yesterday(Locale::number($payments(PaymentStatus::Failed, $periods['yesterday']))))
                ->color($failed > 0 ? 'danger' : 'gray'),
            Stat::make(__('New customers'), Locale::number($customers($periods['today'])))
                ->description($yesterday(Locale::number($customers($periods['yesterday'])))),
        ];
    }
}
