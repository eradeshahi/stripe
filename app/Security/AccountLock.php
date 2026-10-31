<?php

namespace App\Security;

use App\Models\User;
use App\Notifications\Security\AccountLocked;
use Illuminate\Support\Facades\DB;

/**
 * Consecutive failed sign-ins (password or second factor, from any IP) lock the user. A locked user cannot sign in
 * (the login answers with the same generic error) until the emailed single-use link or an owner unlocks it.
 * Existing sessions are left alone so an attacker cannot log the real user out by failing on purpose.
 */
final class AccountLock
{
    public function __construct(private SecurityLog $log) {}

    public function registerFailure(User $user): void
    {
        $locked = DB::transaction(function () use ($user): bool {
            $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                return false;
            }

            $attempts = $fresh->failed_login_attempts + 1;
            $lock = $fresh->locked_at === null && $attempts >= (int) config('security.login.account_lock_threshold');

            $fresh->forceFill(['failed_login_attempts' => $attempts] + ($lock ? ['locked_at' => now()] : []))->saveQuietly();
            $user->setRawAttributes($fresh->getAttributes(), true);

            return $lock;
        });

        if ($locked) {
            $this->log->record('account_locked', $user, ['failed_attempts' => $user->failed_login_attempts]);
            $user->notify(new AccountLocked($this->unlockUrl($user)));
        }
    }

    public function unlockUrl(User $user): string
    {
        return SecureUrl::temporarySignedRoute(
            'filament.dashboard.security.unlock',
            now()->addHours((int) config('security.login.unlock_link_hours')),
            ['user' => $user->getKey(), 'lock' => $user->locked_at?->getTimestamp()],
        );
    }

    /** The link carries the lock's timestamp, so it works once and only for the lock it was sent for. */
    public function unlockWithLink(User $user, string $lock): bool
    {
        if ($user->locked_at === null || ! hash_equals((string) $user->locked_at->getTimestamp(), $lock)) {
            return false;
        }

        $this->unlock($user, 'email_link');

        return true;
    }

    public function unlock(User $user, string $via): void
    {
        $user->forceFill(['locked_at' => null, 'failed_login_attempts' => 0])->saveQuietly();
        $this->log->record('account_unlocked', $user, ['via' => $via]);
    }

    public function reset(User $user): void
    {
        if ($user->failed_login_attempts > 0) {
            $user->forceFill(['failed_login_attempts' => 0])->saveQuietly();
        }
    }
}
