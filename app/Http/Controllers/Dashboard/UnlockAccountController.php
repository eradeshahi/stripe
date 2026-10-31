<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\AccountLock;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Target of the signed, single-use link in the "account locked" email. */
class UnlockAccountController extends Controller
{
    public function __invoke(Request $request, User $user, AccountLock $lock): RedirectResponse
    {
        $unlocked = $lock->unlockWithLink($user, (string) $request->query('lock'));

        $unlocked
            ? Notification::make()->success()->title('Your account is unlocked')->body('You can sign in again.')->send()
            : Notification::make()->warning()->title('This unlock link is no longer valid')->send();

        return redirect()->to(filament()->getLoginUrl());
    }
}
