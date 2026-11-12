<?php

namespace App\Http\Controllers;

use App\Billing\Services\SetupSessionService;
use Illuminate\Http\RedirectResponse;

/** The customer coming back from a gateway's save-a-method page; the token is the session's single secret. */
class SetupReturnController extends Controller
{
    public function __invoke(SetupSessionService $setups, string $token): RedirectResponse
    {
        $target = $setups->handleReturn($token);

        abort_if($target === null, 404);

        return redirect()->away($target)->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
    }
}
