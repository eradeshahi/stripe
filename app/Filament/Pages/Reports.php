<?php

namespace App\Filament\Pages;

use App\Billing\Services\MetricsService;
use App\Filament\Concerns\TranslatesPageLabels;
use App\Filament\Support\NavGroups;
use App\Filament\Widgets\Reports\FailedPaymentsStats;
use App\Filament\Widgets\Reports\MrrMovementsChart;
use App\Filament\Widgets\Reports\RevenueChart;
use App\Filament\Widgets\Reports\SubscriptionsByStatusChart;
use App\Filament\Widgets\Reports\TopCustomers;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Read-only for every role. One currency at a time; the range defaults to the last 12 months. */
class Reports extends BaseDashboard
{
    use HasFiltersForm;
    use TranslatesPageLabels;

    protected static string $routePath = 'reports';

    protected static ?string $slug = 'reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::REPORTS;

    protected static ?string $title = 'Reports';

    protected static ?int $navigationSort = 0;

    public function getWidgets(): array
    {
        return [RevenueChart::class, MrrMovementsChart::class, SubscriptionsByStatusChart::class, FailedPaymentsStats::class, TopCustomers::class];
    }

    public function getColumns(): int|array
    {
        return 1;
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('arAging')->label('AR aging')->icon(Heroicon::OutlinedClock)->color('gray')->url(Dashboard::getUrl())];
    }

    public function filtersForm(Schema $schema): Schema
    {
        $currencies = app(MetricsService::class)->currencies();

        return $schema->components([
            DatePicker::make('from')->label('From')->native(false)->maxDate(now()),
            DatePicker::make('until')->label('Until')->native(false)->maxDate(now()),
            Select::make('currency')
                ->options(array_combine($currencies, array_map('strtoupper', $currencies)))
                ->placeholder(strtoupper($currencies[0] ?? 'usd'))
                ->visible(count($currencies) > 1),
        ])->columns(3);
    }
}
