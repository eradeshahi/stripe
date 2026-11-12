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
use App\Filament\Widgets\Overview\PastDueSubscriptions;
use App\Filament\Widgets\Overview\PaymentGatewayNotice;
use App\Filament\Widgets\Overview\PaymentsNeedingAttention;
use App\Filament\Widgets\Overview\TodayStats;
use App\Filament\Widgets\Overview\UpcomingRenewals;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/** Home, laid out like Stripe's: today, then the overview metrics, then what needs attention. */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::TOP;

    protected static ?string $title = 'Home';

    protected static ?int $navigationSort = -10;

    public function getTitle(): string|Htmlable
    {
        return __('Home');
    }

    public static function getNavigationLabel(): string
    {
        return __('Home');
    }

    public function getWidgets(): array
    {
        return [
            OnboardingChecklistWidget::class, PaymentGatewayNotice::class,
            TodayStats::class, OverviewStats::class, MrrTrendChart::class,
            OverdueInvoices::class, PastDueSubscriptions::class, PaymentsNeedingAttention::class,
            UpcomingRenewals::class, ArAging::class,
        ];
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
