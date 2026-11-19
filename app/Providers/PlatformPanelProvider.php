<?php

namespace App\Providers;

use App\Filament\Auth\Login;
use App\Filament\Platform\Pages\PlatformDashboard;
use App\Http\Middleware\DashboardSecurityHeaders;
use App\Http\Middleware\EnforceDashboardSecurity;
use App\Http\Middleware\EnforceSessionTimeouts;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Operator console at /platform for users flagged is_platform_admin. It never activates a BillingContext, so
 * tenant models stay unreadable here; resources expose account-level aggregates only. Sign-in uses the dashboard's
 * security (throttling, lockout, mandatory two-factor authentication, session timeouts).
 */
class PlatformPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        Gate::define('platform.admin', fn ($user) => (bool) $user->is_platform_admin);
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('platform')
            ->path('platform')
            ->login(Login::class)
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()], isRequired: true)
            ->brandName(config('billing.brand').' Platform')
            ->colors(['primary' => Color::Rose])
            ->discoverResources(in: app_path('Filament/Platform/Resources'), for: 'App\Filament\Platform\Resources')
            ->discoverPages(in: app_path('Filament/Platform/Pages'), for: 'App\Filament\Platform\Pages')
            ->discoverWidgets(in: app_path('Filament/Platform/Widgets'), for: 'App\Filament\Platform\Widgets')
            ->pages([PlatformDashboard::class])
            ->middleware([
                DashboardSecurityHeaders::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([EnforceSessionTimeouts::class, Authenticate::class, EnforceDashboardSecurity::class], isPersistent: true);
    }
}
