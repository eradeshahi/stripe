<?php

namespace App\Http\Middleware;

use App\Billing\Support\BillingContext;
use App\Billing\Support\Locale;
use Closure;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dashboard language and time zone: the signed-in user's override, else the active account's setting. It runs after
 * DashboardContext (and persistently for Livewire updates), so the account is already known. The API and hosted
 * customer pages never go through it.
 */
class ApplyLocale
{
    public function __construct(private BillingContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('locale.previous', app()->getLocale());

        $account = $this->context->active() ? $this->context->account() : null;

        app()->setLocale(Locale::forUser(Auth::user(), $account));
        FilamentTimezone::set(Locale::timezone());

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($previous = $request->attributes->get('locale.previous')) {
            app()->setLocale($previous);
        }

        FilamentTimezone::set(null);
    }
}
