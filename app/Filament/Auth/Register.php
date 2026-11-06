<?php

namespace App\Filament\Auth;

use App\Billing\Services\SignupService;
use App\Http\Rules\SignupEmail;
use App\Models\User;
use App\Security\PasswordPolicy;
use Filament\Auth\Http\Responses\Contracts\RegistrationResponse;
use Filament\Auth\Pages\Register as BaseRegister;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;

/** Self-service signup: creates the account, its owner and a test key. Gated by billing.signup.enabled. */
class Register extends BaseRegister
{
    #[Unexposed]
    public function mount(): void
    {
        $this->assertEnabled();

        parent::mount();
    }

    #[Exposed]
    public function register(): ?RegistrationResponse
    {
        $this->assertEnabled();

        if (RateLimiter::tooManyAttempts($this->throttleKey(), (int) config('billing.signup.max_per_hour'))) {
            Notification::make()->title(__('Too many signups from your network. Try again later.'))->danger()->send();

            return null;
        }

        return parent::register();
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getNameFormComponent(),
            TextInput::make('account_name')->label('Company or product name')->required()->maxLength(255),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    protected function getEmailFormComponent(): Component
    {
        // Case-insensitive on every driver (SQLite and Postgres compare case-sensitively; older users may be mixed case).
        return parent::getEmailFormComponent()->rule('email:rfc')->rule(new SignupEmail)
            ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                if (User::query()->whereRaw('lower(email) = ?', [Str::lower(trim((string) $value))])->exists()) {
                    $fail('validation.unique')->translate(['attribute' => 'email']);
                }
            });
    }

    protected function getPasswordFormComponent(): Component
    {
        // Password::defaults() (PasswordPolicy) comes from the parent; the email and name are only known here.
        return parent::getPasswordFormComponent()->maxLength(PasswordPolicy::MAX)
            ->rule(fn () => PasswordPolicy::notPersonal($this->data['email'] ?? null, $this->data['name'] ?? null));
    }

    protected function handleRegistration(#[SensitiveParameter] array $data): Model
    {
        RateLimiter::hit($this->throttleKey(), 3600);

        // The form hashed the password for the generic flow; the model's hashed cast accepts it as is.
        return app(SignupService::class)->register($data['name'], $data['email'], $data['account_name'], $data['password']);
    }

    private function assertEnabled(): void
    {
        abort_unless(config('billing.signup.enabled'), 404);
    }

    private function throttleKey(): string
    {
        return 'billing:signup:'.request()->ip();
    }
}
