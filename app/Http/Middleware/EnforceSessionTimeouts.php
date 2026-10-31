<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Security\UserSessions;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the session after the idle timeout, after the absolute lifetime, or when it started before
 * users.sessions_invalidated_at (password change, "log out other sessions"), and sends the request to the login
 * page like any unauthenticated one. Background polling does not count as activity.
 */
class EnforceSessionTimeouts
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user instanceof User && $request->hasSession()) {
            $session = $request->session();
            $now = now()->getTimestamp();
            $started = $session->get(UserSessions::STARTED_AT);
            $invalidatedAt = $user->sessions_invalidated_at?->getTimestamp();

            if ($started === null && $invalidatedAt === null) {
                $started = $now;
                $session->put(UserSessions::STARTED_AT, $now);
            }

            $last = (int) $session->get(UserSessions::LAST_ACTIVITY, $now);

            if ($started === null
                || ($invalidatedAt !== null && $started < $invalidatedAt)
                || $now - $last > 60 * (int) config('security.session.idle_timeout_minutes')
                || $now - $started > 60 * (int) config('security.session.absolute_lifetime_minutes')) {
                Auth::guard()->logout();
                $session->invalidate();
                $session->regenerateToken();

                throw new AuthenticationException('Your session has expired.', [], Filament::getLoginUrl());
            }

            if (! $this->isBackgroundPoll($request)) {
                $session->put(UserSessions::LAST_ACTIVITY, $now);
            }
        }

        return $next($request);
    }

    private function isBackgroundPoll(Request $request): bool
    {
        $components = $request->input('components');

        if (! $request->hasHeader('X-Livewire') || ! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            $calls = $component['calls'] ?? [];

            if (($component['updates'] ?? []) !== [] || $calls === [] || collect($calls)->contains(fn ($call) => ($call['method'] ?? null) !== '$refresh')) {
                return false;
            }
        }

        return true;
    }
}
