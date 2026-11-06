<?php

namespace App\Http\Controllers\Dashboard;

use App\Billing\Support\BillingContext;
use App\Filament\Auth\ConfirmPassword;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\PasswordConfirmation;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ContextController extends Controller
{
    public function mode(Request $request): RedirectResponse
    {
        $mode = $request->validate(['mode' => ['required', 'in:test,live']])['mode'];

        if ($mode === 'live' && ! app(BillingContext::class)->account()->live_enabled) {
            Notification::make()->title('Live mode is locked')
                ->body('Request live access from the overview checklist. The platform team will review your account.')
                ->warning()->send();

            return redirect()->to(filament()->getUrl());
        }

        // The first switch to live mode in a session needs a recent password confirmation.
        if ($mode === 'live' && ! $request->session()->get('security.live_confirmed')) {
            if (! app(PasswordConfirmation::class)->isRecent()) {
                $request->session()->put(ConfirmPassword::INTENT_KEY, 'live_mode');

                return redirect()->route('filament.dashboard.security.confirm-password');
            }

            ConfirmPassword::enterLiveMode();

            return redirect()->to(filament()->getUrl());
        }

        $request->user()->update(['dashboard_livemode' => $mode === 'live']);

        return redirect()->to(filament()->getUrl());
    }

    public function account(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $id = $request->validate(['account' => ['required', 'string']])['account'];

        abort_unless($user->accessibleAccounts()->contains('id', $id), 403);

        $user->update(['current_account_id' => $id]);
        $request->session()->regenerate();

        return redirect()->to(filament()->getUrl());
    }
}
