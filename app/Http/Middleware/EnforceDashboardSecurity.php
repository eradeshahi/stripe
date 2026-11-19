<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * After Authenticate: a forced password change comes first (initial owner password), then MFA enrollment when the
 * user's role or an account setting requires it. Only the pages that fix the situation, and logout, stay reachable.
 * Also registered as the panel's "MFA required" middleware, so it decides per user instead of for everyone.
 */
class EnforceDashboardSecurity
{
    private const ALWAYS_ALLOWED = ['filament.dashboard.auth.logout', 'filament.platform.auth.logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user instanceof User || $request->routeIs(...self::ALWAYS_ALLOWED)) {
            return $next($request);
        }

        $profile = 'filament.dashboard.auth.profile';
        $setUp = 'filament.dashboard.auth.multi-factor-authentication.set-up-required';

        if ($user->must_change_password && ! $request->routeIs($profile)) {
            return redirect()->to(Filament::getPanel('dashboard')->getProfileUrl());
        }

        // The platform panel enforces MFA through its own Filament setting; it shares only the forced password change.
        if (Filament::getCurrentPanel()?->getId() !== 'dashboard') {
            return $next($request);
        }

        // A self-service signup confirms its email first (Filament's verification prompt), then sets up MFA.
        if (! $user->must_change_password && $user->hasVerifiedEmail() && ! $user->hasMultiFactor() && ! $request->routeIs($profile, $setUp) && $user->requiresMultiFactor()) {
            return redirect()->to(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
        }

        return $next($request);
    }
}
