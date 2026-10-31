<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/** "Sudo mode": sensitive dashboard actions need the password re-entered within security.password_confirmation_seconds. */
final class PasswordConfirmation
{
    public const SESSION_KEY = 'auth.password_confirmed_at';

    public function isRecent(): bool
    {
        $at = (int) session(self::SESSION_KEY, 0);

        return $at > 0 && now()->getTimestamp() - $at < (int) config('security.password_confirmation_seconds');
    }

    public function markConfirmed(): void
    {
        session()->put(self::SESSION_KEY, now()->getTimestamp());
    }

    public function confirm(#[SensitiveParameter] mixed $password): bool
    {
        $user = Auth::user();

        if (! $user instanceof User || ! is_string($password)) {
            return false;
        }

        $key = 'security:password-confirm:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return false;
        }

        if (! Hash::check($password, $user->getAuthPassword())) {
            RateLimiter::hit($key, 300);
            app(SecurityLog::class)->record('password_confirmation_failed', $user);

            return false;
        }

        RateLimiter::clear($key);
        $this->markConfirmed();

        return true;
    }

    /** Server-side gate for services behind sensitive actions, independent of what the UI rendered. */
    public function ensureRecent(): void
    {
        if (! $this->isRecent()) {
            throw new AuthorizationException('Confirm your password to continue.');
        }
    }
}
