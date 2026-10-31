<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Events\Dispatcher;

/** Sign-in side effects for the dashboard guard: failure counting, device tracking, session markers, audit. */
final class AuthEventSubscriber
{
    public function __construct(
        private SecurityLog $log,
        private AccountLock $lock,
        private DeviceTracker $devices,
    ) {}

    public function onLogin(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $request = request();
        $this->lock->reset($user);
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip(), 'dashboard_livemode' => false])->saveQuietly();

        if ($request->hasSession()) {
            $request->session()->put([
                UserSessions::STARTED_AT => now()->getTimestamp(),
                UserSessions::LAST_ACTIVITY => now()->getTimestamp(),
                PasswordConfirmation::SESSION_KEY => now()->getTimestamp(),
            ]);
        }

        $this->log->record('login_succeeded', $user);
        $this->devices->signedIn($user, $request);
    }

    public function onFailed(Failed $event): void
    {
        $user = $event->user instanceof User ? $event->user : null;

        $this->log->record('login_failed', $user, ['reason' => $user ? 'credentials' : 'unknown_email'], $event->credentials['email'] ?? null);

        if ($user !== null) {
            $this->lock->registerFailure($user);
        }
    }

    public function onResetLinkSent(PasswordResetLinkSent $event): void
    {
        if ($event->user instanceof User) {
            $this->log->record('password_reset_requested', $event->user);
        }
    }

    public function onPasswordReset(PasswordReset $event): void
    {
        if ($event->user instanceof User) {
            $this->log->record('password_reset_completed', $event->user);
        }
    }

    /** @return array<class-string, string> */
    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'onLogin',
            Failed::class => 'onFailed',
            PasswordResetLinkSent::class => 'onResetLinkSent',
            PasswordReset::class => 'onPasswordReset',
        ];
    }
}
