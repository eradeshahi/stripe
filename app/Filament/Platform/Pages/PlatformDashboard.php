<?php

namespace App\Filament\Platform\Pages;

use App\Filament\Concerns\TranslatesPageLabels;
use App\Filament\Platform\Widgets\PlatformStats;
use Filament\Pages\Dashboard;

class PlatformDashboard extends Dashboard
{
    use TranslatesPageLabels;

    protected static ?string $title = 'Platform overview';

    public function getWidgets(): array
    {
        return [PlatformStats::class];
    }
}
