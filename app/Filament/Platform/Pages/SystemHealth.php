<?php

namespace App\Filament\Platform\Pages;

use App\Billing\Support\HealthCheck;
use App\Filament\Concerns\TranslatesPageLabels;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class SystemHealth extends Page
{
    use TranslatesPageLabels;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static ?string $navigationLabel = 'System health';

    protected static ?string $slug = 'system-health';

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.platform.system-health';

    public static function canAccess(): bool
    {
        return Gate::allows('platform.admin');
    }

    /** @return array{status: string, checked_at: int, checks: array<string, array<string, mixed>>} */
    public function getReport(): array
    {
        return app(HealthCheck::class)->report();
    }
}
