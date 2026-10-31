<?php

namespace App\Providers;

use App\Billing\Services\AuditLogger;
use App\Billing\Support\BillingContext;
use App\Filament\Auth\Register;
use App\Filament\Pages\Dashboard;
use App\Filament\Support\NavGroups;
use App\Http\Controllers\Dashboard\ContextController;
use App\Http\Middleware\DashboardContext;
use App\Models\User;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class DashboardPanelProvider extends PanelProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->scoped(AuditLogger::class);
    }

    public function boot(): void
    {
        $this->app['events']->listen('eloquent.*', function (string $event, array $payload): void {
            if (preg_match('/^eloquent\.(created|updated|deleted): /', $event, $m) && ($payload[0] ?? null) instanceof Model) {
                $this->app->make(AuditLogger::class)->capture($m[1], $payload[0]);
            }
        });

        $role = fn (User $user) => $user->roleIn($this->app->make(BillingContext::class)->accountId());

        Gate::define('billing.write', fn (User $user) => (bool) $role($user)?->canManageBilling());
        Gate::define('developers.write', fn (User $user) => (bool) $role($user)?->canManageKeys());
        Gate::define('settings.write', fn (User $user) => (bool) $role($user)?->canManageTeam());
        Gate::define('account.manage', fn (User $user) => (bool) $role($user)?->canManageAccount());

        FilamentView::registerRenderHook(
            PanelsRenderHook::USER_MENU_BEFORE,
            fn () => Blade::render('<x-dashboard.context-switcher />'),
        );
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('dashboard')
            ->path('dashboard')
            ->login()
            ->registration(config('billing.signup.enabled') ? Register::class : null)
            ->emailVerification()
            ->profile()
            ->brandName(config('billing.brand'))
            ->colors(['primary' => Color::Indigo])
            ->navigationGroups(array_map(NavigationGroup::make(...), NavGroups::ORDER))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->pages([Dashboard::class])
            ->middleware([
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
            ->authMiddleware([Authenticate::class, DashboardContext::class], isPersistent: true)
            ->authenticatedRoutes(function (): void {
                Route::post('context/mode', [ContextController::class, 'mode'])->name('context.mode');
                Route::post('context/account', [ContextController::class, 'account'])->name('context.account');
            });
    }
}
