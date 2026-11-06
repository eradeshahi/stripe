<?php

namespace App\Http\Middleware;

use App\Billing\Support\Locale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Language of signed-out dashboard pages (sign-in, password reset, invitation, signup): the visitor's cookie when it
 * names a supported language, else config('app.locale'). Signed-in users are left to ApplyLocale.
 */
class GuestLocale
{
    public const COOKIE = 'billing_locale';

    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check()) {
            return $next($request);
        }

        $request->attributes->set('guest_locale.previous', app()->getLocale());
        app()->setLocale(self::resolve($request));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($previous = $request->attributes->get('guest_locale.previous')) {
            app()->setLocale($previous);
        }
    }

    public static function resolve(Request $request): string
    {
        $cookie = $request->cookie(self::COOKIE);

        return (is_string($cookie) && in_array($cookie, Locale::SUPPORTED, true) ? $cookie : null)
            ?? Locale::normalize(config('app.locale'))
            ?? Locale::DEFAULT;
    }
}
