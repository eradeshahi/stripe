<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Security\PasswordPolicy;
use Filament\Auth\Pages\PasswordReset\ResetPassword as BaseResetPassword;
use Filament\Schemas\Components\Component;

/** The reset itself never signs the user in, so the next login still asks for the second factor. */
class ResetPassword extends BaseResetPassword
{
    protected function getPasswordFormComponent(): Component
    {
        $name = User::query()->where('email', (string) $this->email)->value('name');

        return parent::getPasswordFormComponent()
            ->rule(fn () => PasswordPolicy::notPersonal($this->email, $name))
            ->maxLength(PasswordPolicy::MAX);
    }
}
