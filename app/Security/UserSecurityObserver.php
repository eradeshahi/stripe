<?php

namespace App\Security;

use App\Models\User;
use App\Notifications\Security\SecurityAlert;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/** Credential changes, whichever screen made them: invalidate what the old credential granted and tell the user. */
final class UserSecurityObserver
{
    public function updating(User $user): void
    {
        if ($user->isDirty('password')) {
            $user->forceFill([
                'password_changed_at' => now(),
                'remember_token' => Str::random(60),
                'must_change_password' => false,
                'locked_at' => null,
                'failed_login_attempts' => 0,
            ]);
        }
    }

    public function updated(User $user): void
    {
        $request = app()->bound('request') ? request() : null;
        $alert = fn (string $type) => $user->notify(new SecurityAlert($type, $request?->ip(), $request?->userAgent()));

        if ($user->wasChanged('password')) {
            Password::broker()->getRepository()->delete($user);
            app(UserSessions::class)->invalidateOthers($user);
            app(SecurityLog::class)->record('password_changed', $user);
            $alert(SecurityAlert::PASSWORD_CHANGED);
        }

        if ($user->wasChanged('app_authentication_secret')) {
            $enabled = filled($user->app_authentication_secret);
            app(SecurityLog::class)->record($enabled ? 'mfa_enabled' : 'mfa_disabled', $user);
            $alert($enabled ? SecurityAlert::MFA_ENABLED : SecurityAlert::MFA_DISABLED);
        }

        if ($user->wasChanged('app_authentication_recovery_codes')) {
            $before = (array) ($user->getOriginal('app_authentication_recovery_codes') ?? []);
            $after = (array) ($user->app_authentication_recovery_codes ?? []);

            if ($user->hasMultiFactor() && count($after) === count($before) - 1 && array_diff($after, $before) === []) {
                app(SecurityLog::class)->record('recovery_code_used', $user, ['remaining' => count($after)]);
                $alert(SecurityAlert::RECOVERY_CODE_USED);
            } elseif ($after !== [] && $before !== []) {
                app(SecurityLog::class)->record('recovery_codes_regenerated', $user);
            }
        }
    }
}
