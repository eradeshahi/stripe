<?php

namespace App\Providers;

use App\Billing\Support\BillingContext;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class OnboardingServiceProvider extends ServiceProvider
{
    /** Dashboard write abilities (DashboardPanelProvider); a suspended account keeps none of them. */
    private const WRITE_ABILITIES = ['billing.write', 'developers.write', 'settings.write', 'account.manage'];

    public function boot(): void
    {
        Gate::before(function ($user, string $ability) {
            if (in_array($ability, self::WRITE_ABILITIES, true) && $this->suspended()) {
                return false;
            }

            return null;
        });

        FilamentView::registerRenderHook(
            PanelsRenderHook::CONTENT_BEFORE,
            fn () => Filament::getCurrentPanel()?->getId() === 'dashboard' && $this->suspended()
                ? Blade::render('<x-dashboard.suspended-banner />')
                : '',
        );
    }

    private function suspended(): bool
    {
        $context = app(BillingContext::class);

        return $context->active() && $context->account()->isSuspended();
    }
}
