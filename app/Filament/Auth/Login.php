<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Security\AccountLock;
use App\Security\LoginThrottle;
use App\Security\SecurityLog;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Filament's login (timeboxed, generic error, MFA challenge, session regeneration) plus: throttling per email + IP
 * and per IP with exponential lockout, account lock after repeated failures, failed second factors counted like
 * failed passwords, and no "remember me".
 */
class Login extends BaseLogin
{
    public function authenticate(): ?LoginResponse
    {
        $email = $this->throttleIdentity((string) ($this->data['email'] ?? ''));
        $ip = request()->ip();
        $throttle = app(LoginThrottle::class);

        if (($seconds = $throttle->availableIn($email, $ip)) > 0) {
            $this->throttled($seconds);

            return null;
        }

        $mfaUser = filled($this->userUndertakingMultiFactorAuthentication) ? $this->getUserUndertakingMultiFactorAuthentication() : null;

        try {
            $response = parent::authenticate();
        } catch (ValidationException $e) {
            if ($mfaUser instanceof User) {
                app(SecurityLog::class)->record('mfa_failed', $mfaUser);
                app(AccountLock::class)->registerFailure($mfaUser);
            }

            if (($lockout = $throttle->hit($email, $ip)) > 0) {
                event(new Lockout(request()));
                app(SecurityLog::class)->record('lockout', User::query()->where('email', $email)->first(), ['seconds' => $lockout], $email);
            }

            throw $e;
        }

        if ($response !== null) {
            $throttle->clear($email, $ip);
        }

        return $response;
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        return parent::isUserAllowedToAccessPanel($user) && ! ($user instanceof User && $user->isLocked());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
        ]);
    }

    protected function getCredentialsFromFormData(#[\SensitiveParameter] array $data): array
    {
        return ['email' => Str::lower(trim((string) $data['email'])), 'password' => $data['password']];
    }

    /** MySQL collations match case, accent and width variants of the stored address: throttle the account, not the spelling. */
    private function throttleIdentity(string $typed): string
    {
        $typed = Str::lower(trim($typed));

        return Str::lower((string) (User::query()->where('email', $typed)->value('email') ?? $typed));
    }

    private function throttled(int $seconds): void
    {
        Notification::make()->danger()
            ->title(__('Too many sign-in attempts'))
            ->body(__('Try again in :seconds seconds.', ['seconds' => $seconds]))
            ->send();
    }
}
