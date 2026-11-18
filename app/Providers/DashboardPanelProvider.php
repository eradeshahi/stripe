<?php

namespace App\Providers;

use App\Billing\Services\AuditLogger;
use App\Billing\Support\BillingContext;
use App\Filament\Auth\AcceptInvitation;
use App\Filament\Auth\ConfirmPassword;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Pages\Dashboard;
use App\Filament\Support\NavGroups;
use App\Http\Controllers\Dashboard\ContextController;
use App\Http\Controllers\Dashboard\GuestLanguageController;
use App\Http\Controllers\Dashboard\UnlockAccountController;
use App\Http\Middleware\ApplyLocale;
use App\Http\Middleware\DashboardContext;
use App\Http\Middleware\DashboardSecurityHeaders;
use App\Http\Middleware\EnforceDashboardSecurity;
use App\Http\Middleware\EnforceSessionTimeouts;
use App\Http\Middleware\GuestLocale;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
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
            PanelsRenderHook::SIMPLE_LAYOUT_END,
            fn () => auth()->check() ? '' : Blade::render('<x-dashboard.guest-language />'),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::USER_MENU_BEFORE,
            fn () => Blade::render('<x-dashboard.context-switcher />'),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            fn () => auth()->check() ? Blade::render('<x-dashboard.sandbox-notice />') : '',
        );
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('dashboard')
            ->path('dashboard')
            // Dashboard security: see README "Dashboard security" and config/security.php.
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->profile(EditProfile::class)
            ->registration(config('billing.signup.enabled') ? Register::class : null)
            ->emailVerification()
            ->emailChangeVerification()
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()], isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(EnforceDashboardSecurity::class)
            ->databaseNotifications()
            ->brandName(config('billing.brand'))
            ->colors(['primary' => Color::Indigo])
            ->viteTheme('resources/css/filament/dashboard/theme.css')
            ->navigationGroups(array_combine(NavGroups::ORDER, array_map(fn (string $group) => NavigationGroup::make()->label(fn () => __($group)), NavGroups::ORDER)))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->pages([Dashboard::class])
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
            ->middleware([GuestLocale::class], isPersistent: true)
            ->authMiddleware([EnforceSessionTimeouts::class, Authenticate::class, EnforceDashboardSecurity::class, DashboardContext::class, ApplyLocale::class], isPersistent: true)
            ->routes(function (): void {
                Route::get('unlock/{user}', UnlockAccountController::class)->middleware(['signed', 'throttle:10,1'])->name('security.unlock');
                Route::post('language', GuestLanguageController::class)->middleware('throttle:60,1')->name('guest-language');
                Route::get('invitations/{token}', AcceptInvitation::class)->middleware('throttle:30,1')->name('invitations.accept');
            })
            ->authenticatedRoutes(function (): void {
                Route::post('context/mode', [ContextController::class, 'mode'])->name('context.mode');
                Route::post('context/account', [ContextController::class, 'account'])->name('context.account');
                Route::get('confirm-password', ConfirmPassword::class)->name('security.confirm-password');
            });
    }
}
