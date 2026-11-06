<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Security\PasswordPolicy;
use App\Security\SecureUrl;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

/** Changing the password or email needs the current password (Filament); a forced change is announced here. */
class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        /** @var User $user */
        $user = $this->getUser();

        return parent::form($schema)->components([
            Text::make(__('You must choose a new password before you can use the dashboard.'))
                ->color('danger')
                ->visible(fn () => (bool) $user->fresh()?->must_change_password),
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ]);
    }

    protected function getPasswordFormComponent(): Component
    {
        /** @var User $user */
        $user = $this->getUser();

        return parent::getPasswordFormComponent()
            ->rule(fn () => PasswordPolicy::notPersonal($user->email, $user->name))
            ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail) use ($user): void {
                if (is_string($value) && Hash::check($value, $user->getAuthPassword())) {
                    $fail(__('Choose a password different from your current one.'));
                }
            })
            ->maxLength(PasswordPolicy::MAX)
            ->required(fn () => (bool) $user->fresh()?->must_change_password);
    }

    /** Both links (verify, to the new address; block, to the old one) are built on APP_URL, never on the Host header. */
    protected function sendEmailChangeVerification(Model $record, string $newEmail): void
    {
        SecureUrl::onAppUrl(fn () => parent::sendEmailChangeVerification($record, $newEmail));
    }

    protected function getRedirectUrl(): ?string
    {
        return filament()->getUrl();
    }
}
