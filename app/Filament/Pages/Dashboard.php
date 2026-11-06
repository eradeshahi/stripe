<?php

namespace App\Filament\Pages;

use App\Billing\Services\MetricsService;
use App\Billing\Services\MetricsSnapshots;
use App\Filament\Support\NavGroups;
use App\Filament\Widgets\Overview\ArAging;
use App\Filament\Widgets\Overview\MrrTrendChart;
use App\Filament\Widgets\Overview\OnboardingChecklistWidget;
use App\Filament\Widgets\Overview\OverdueInvoices;
use App\Filament\Widgets\Overview\OverviewStats;
use App\Filament\Widgets\Overview\PaymentGatewayNotice;
use App\Filament\Widgets\Overview\UpcomingRenewals;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::OVERVIEW;

    protected static ?string $title = 'Overview';

    protected static ?int $navigationSort = -10;

    public function getTitle(): string|Htmlable
    {
        return __('Overview');
    }

    public static function getNavigationLabel(): string
    {
        return __('Overview');
    }

    public function getWidgets(): array
    {
        return [OnboardingChecklistWidget::class, PaymentGatewayNotice::class, OverviewStats::class, MrrTrendChart::class, UpcomingRenewals::class, OverdueInvoices::class, ArAging::class];
    }

    public function getSubheading(): ?string
    {
        $age = intdiv(max(0, now()->getTimestamp() - app(MetricsSnapshots::class)->get($this->filters['currency'] ?? null)['computed_at']), 60);

        return $age < 1 ? __('Updated just now') : __('Updated :age min ago', ['age' => $age]);
    }

    public function filtersForm(Schema $schema): Schema
    {
        $currencies = app(MetricsService::class)->currencies();

        return $schema->components([
            Select::make('currency')
                ->options(array_combine($currencies, array_map('strtoupper', $currencies)))
                ->placeholder(strtoupper($currencies[0] ?? 'usd'))
                ->visible(count($currencies) > 1),
        ]);
    }
}
