<?php

namespace App\Http\Controllers\Dashboard;

use App\Billing\Support\Locale;
use App\Http\Middleware\GuestLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

class GuestLanguageController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $locale = $request->input('locale');

        abort_unless(is_string($locale) && in_array($locale, Locale::SUPPORTED, true), 422);

        Cookie::queue(GuestLocale::COOKIE, $locale, 60 * 24 * 365);

        // Back to the page the switch was on, never to another host.
        $previous = url()->previous();
        $sameHost = parse_url($previous, PHP_URL_HOST) === $request->getHost();

        return redirect()->to($sameHost ? $previous : route('filament.dashboard.auth.login'));
    }
}
