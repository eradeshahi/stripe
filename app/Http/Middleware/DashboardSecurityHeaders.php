<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard is never framed (clickjacking on key and team actions). Pages opened from an emailed token link send
 * no Referer at all, so the token cannot leak to logs through the requests those pages make.
 */
class DashboardSecurityHeaders
{
    private const TOKEN_PAGES = [
        'filament.dashboard.auth.password-reset.reset',
        'filament.dashboard.invitations.accept',
        'filament.dashboard.security.unlock',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Pages can carry a key or secret shown once: never kept by the browser or a proxy.
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', $request->routeIs(...self::TOKEN_PAGES) ? 'no-referrer' : 'same-origin');

        return $response;
    }
}
