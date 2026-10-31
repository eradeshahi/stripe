<?php

namespace App\Http\Controllers\Dashboard;

use App\Billing\Support\BillingContext;
use App\Http\Controllers\Controller;
use App\Models\User;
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

        return redirect()->to(filament()->getUrl());
    }
}
