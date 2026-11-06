<?php

namespace App\Filament\Pages;

use App\Filament\Support\NavGroups;
use App\Filament\Widgets\Overview\DeveloperStats;
use App\Filament\Widgets\Overview\FailingEndpoints;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/** Read-only for every role; developers.write only matters on the resources reached from here. */
class DevelopersOverview extends BaseDashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'developers-overview';

    protected static ?string $slug = 'developers-overview';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::DEVELOPERS;

    protected static ?string $navigationLabel = 'Overview';

    protected static ?string $title = 'Developers overview';

    protected static ?int $navigationSort = 0;

    public function getTitle(): string|Htmlable
    {
        return __('Developers overview');
    }

    public static function getNavigationLabel(): string
    {
        return __('Overview');
    }

    public function getWidgets(): array
    {
        return [DeveloperStats::class, FailingEndpoints::class];
    }

    public function getColumns(): int|array
    {
        return 1;
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('window')->label('Period')->selectablePlaceholder(false)->default('24h')
                ->options(['24h' => __('Last 24 hours'), '7d' => __('Last 7 days')]),
        ]);
    }
}
