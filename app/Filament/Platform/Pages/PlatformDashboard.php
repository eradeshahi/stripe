<?php

namespace App\Filament\Platform\Pages;

use App\Filament\Platform\Widgets\PlatformStats;
use Filament\Pages\Dashboard;

class PlatformDashboard extends Dashboard
{
    protected static ?string $title = 'Platform overview';

    public function getWidgets(): array
    {
        return [PlatformStats::class];
    }
}
