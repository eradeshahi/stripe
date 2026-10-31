<?php

namespace App\Providers;

use App\Models\User;
use App\Security\AuthEventSubscriber;
use App\Security\PasswordPolicy;
use App\Security\UserSecurityObserver;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

/** Dashboard account security; see config/security.php and README "Dashboard security". */
class SecurityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Password::defaults(fn () => PasswordPolicy::defaults());

        User::observe(UserSecurityObserver::class);
        Event::subscribe(AuthEventSubscriber::class);
    }
}
