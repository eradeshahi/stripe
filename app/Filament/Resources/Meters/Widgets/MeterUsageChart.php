<?php

namespace App\Filament\Resources\Meters\Widgets;

use App\Billing\Services\UsageAggregator;
use App\Billing\Support\JalaliDate;
use App\Billing\Support\Locale;
use App\Models\BillingMeter;
use App\Models\Customer;
use App\Models\MeterEvent;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\ChartWidget\Concerns\HasFiltersSchema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

/** Daily event summaries of one meter, for all customers together or for a single one. */
class MeterUsageChart extends ChartWidget
{
    // No polling: a chart refreshing every 5 seconds would count as activity and defeat the idle timeout.
    protected ?string $pollingInterval = null;

    use HasFiltersSchema;

    public function getHeading(): string|Htmlable|null
    {
        return __('Event summaries');
    }

    private const DAY = 86400;

    private const MAX_CUSTOMERS = 200;

    public ?Model $record = null;

    protected int|string|array $columnSpan = 'full';

    public function filtersSchema(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('days')->label('Range')->default(30)
                ->options([7 => __('Last 7 days'), 30 => __('Last 30 days'), 90 => __('Last 90 days')]),
            Select::make('customer')->label('Customer')->placeholder(__('All customers'))->searchable()
                ->options(fn () => $this->customerOptions()),
        ]);
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        /** @var BillingMeter $meter */
        $meter = $this->record;
        $days = in_array((int) ($this->filters['days'] ?? 30), [7, 30, 90], true) ? (int) ($this->filters['days'] ?? 30) : 30;
        $to = (intdiv(time(), self::DAY) + 1) * self::DAY;
        $from = $to - $days * self::DAY;
        $totals = array_fill(0, $days, '0');

        foreach ($this->customerIds($meter, $from, $to) as $customerId) {
            foreach (app(UsageAggregator::class)->buckets($meter, $customerId, $from, $to, self::DAY) as $index => $value) {
                $totals[$index] = bcadd($totals[$index], $value, 8);
            }
        }

        return [
            'datasets' => [[
                'label' => "{$meter->display_name} ({$meter->aggregation})",
                'data' => array_map(fn (string $v) => (float) $v, $totals),
            ]],
            'labels' => array_map(fn (int $i) => Locale::isPersian() ? JalaliDate::format($from + $i * self::DAY, 'd MMM', 'UTC') : CarbonImmutable::createFromTimestampUTC($from + $i * self::DAY)->format('j M'), array_keys($totals)),
        ];
    }

    /** @return list<string> */
    private function customerIds(BillingMeter $meter, int $from, int $to): array
    {
        if ($customer = $this->filters['customer'] ?? null) {
            return [$customer];
        }

        return MeterEvent::query()->where('billing_meter_id', $meter->id)
            ->where('timestamp', '>=', CarbonImmutable::createFromTimestampUTC($from))
            ->where('timestamp', '<', CarbonImmutable::createFromTimestampUTC($to))
            ->distinct()->limit(self::MAX_CUSTOMERS)->pluck('customer_id')->all();
    }

    /** @return array<string, string> */
    private function customerOptions(): array
    {
        $ids = MeterEvent::query()->where('billing_meter_id', $this->record?->getKey())->distinct()->limit(100)->pluck('customer_id');

        return Customer::query()->whereIn('id', $ids)->get()
            ->mapWithKeys(fn (Customer $c) => [$c->id => $c->name ? "{$c->name} ({$c->email})" : (string) ($c->email ?? $c->id)])->all();
    }
}
