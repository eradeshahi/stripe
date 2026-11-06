<?php

namespace App\Filament\Platform\Widgets;

use App\Models\Account;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;

class PlatformStats extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return Gate::allows('platform.admin');
    }

    protected function getStats(): array
    {
        $pending = Account::query()->where('live_enabled', false)->whereNotNull('live_requested_at');

        return [
            Stat::make(__('Accounts'), number_format(Account::query()->count())),
            Stat::make(__('Live enabled'), number_format(Account::query()->where('live_enabled', true)->count())),
            Stat::make(__('Live access requests'), number_format($pending->count()))->color($pending->count() > 0 ? 'warning' : 'gray'),
            Stat::make(__('Suspended'), number_format(Account::query()->whereNotNull('suspended_at')->count())),
        ];
    }
}
