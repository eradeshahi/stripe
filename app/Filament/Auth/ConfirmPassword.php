<?php

namespace App\Filament\Auth;

use App\Security\PasswordConfirmation;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Password re-entry for actions that are not Filament actions (switching to live mode). The pending intent is
 * kept in the session by the caller; only known intents are executed.
 *
 * @property-read Schema $form
 */
class ConfirmPassword extends SimplePage
{
    public const INTENT_KEY = 'security.confirm_intent';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function getTitle(): string|Htmlable
    {
        return __('Confirm your password');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return session(self::INTENT_KEY) === 'live_mode'
            ? __('Live mode holds real customer and billing data. Confirm your password to switch.')
            : __('Confirm your password to continue.');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextInput::make('password')->password()->required()->autocomplete('current-password')->autofocus(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('confirm')->footer([
                Actions::make([Action::make('confirm')->label('Confirm')->submit('confirm')])->fullWidth(),
            ]),
        ]);
    }

    public function confirm(): void
    {
        $password = $this->form->getState()['password'] ?? null;

        if (! app(PasswordConfirmation::class)->confirm($password)) {
            throw ValidationException::withMessages(['data.password' => __('The password is incorrect.')]);
        }

        if (session()->pull(self::INTENT_KEY) === 'live_mode') {
            self::enterLiveMode();
        }

        $this->redirect(filament()->getUrl());
    }

    public static function enterLiveMode(): void
    {
        session()->put('security.live_confirmed', true);
        session()->regenerate();
        Auth::user()->forceFill(['dashboard_livemode' => true])->save();
    }
}
