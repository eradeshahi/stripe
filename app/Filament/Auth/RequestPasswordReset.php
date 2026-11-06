<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Notifications\Security\ResetPasswordNotification;
use App\Security\SecureUrl;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;

/**
 * Same answer and same duration for known and unknown emails. Throttled per IP (visible, says nothing about the
 * email) and per email (silent). The link is built on APP_URL and expires with the token (auth.passwords.users.expire).
 */
class RequestPasswordReset extends BaseRequestPasswordReset
{
    public function request(): void
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        $ipKey = 'security:reset:ip:'.hash('sha256', (string) request()->ip());

        if (RateLimiter::tooManyAttempts($ipKey, (int) config('security.password_reset.max_per_ip'))) {
            $this->getRateLimitedNotification(new TooManyRequestsException(static::class, 'request', (string) request()->ip(), RateLimiter::availableIn($ipKey)))?->send();

            return;
        }

        RateLimiter::hit($ipKey, 3600);

        $email = Str::lower(trim((string) $this->form->getState()['email']));

        app(Timebox::class)->call(fn () => $this->sendLink($email), 1000 * (int) config('security.password_reset.timebox_ms'));

        Notification::make()->success()
            ->title(__('Check your email'))
            ->body(__('If an account exists for this address, we sent a link to reset its password. The link expires in :minutes minutes.', ['minutes' => config('auth.passwords.users.expire')]))
            ->send();

        $this->form->fill();
    }

    private function sendLink(string $email): void
    {
        $user = User::query()->where('email', $email)->first();
        // Keyed on the stored address: MySQL collations also match case, accent and width variants of it.
        $emailKey = 'security:reset:email:'.hash('sha256', Str::lower($user->email ?? $email));

        if (RateLimiter::tooManyAttempts($emailKey, (int) config('security.password_reset.max_per_email'))) {
            return;
        }

        RateLimiter::hit($emailKey, 3600);

        if ($user === null || ! $user->canAccessPanel(Filament::getCurrentOrDefaultPanel())) {
            return;
        }

        // Creating a token deletes the previous one, so only the newest link works.
        $token = Password::broker(Filament::getAuthPasswordBroker())->createToken($user);
        $url = SecureUrl::temporarySignedRoute(
            'filament.dashboard.auth.password-reset.reset',
            now()->addMinutes((int) config('auth.passwords.users.expire')),
            ['email' => $user->getEmailForPasswordReset(), 'token' => $token],
        );

        $user->notify(new ResetPasswordNotification($url));
        event(new PasswordResetLinkSent($user));
    }
}
