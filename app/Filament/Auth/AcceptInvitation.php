<?php

namespace App\Filament\Auth;

use App\Security\PasswordPolicy;
use App\Security\TeamInvitations;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Guest page behind the emailed invitation link: the invitee picks a name and password. It does not sign them in;
 * they log in next (and enroll MFA there when their role requires it).
 *
 * @property-read Schema $form
 */
class AcceptInvitation extends SimplePage
{
    #[Locked]
    public string $token = '';

    #[Locked]
    public ?string $email = null;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(string $token): void
    {
        $this->token = $token;
        $this->email = app(TeamInvitations::class)->find($token)?->email;
        $this->form->fill();
    }

    public function getTitle(): string|Htmlable
    {
        return __('Join the team');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->email ? __('Choose a password for :email.', ['email' => $this->email]) : null;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('password')->password()->revealable()->required()->autocomplete('new-password')
                ->rules(fn () => PasswordPolicy::rules($this->email, $this->data['name'] ?? null))
                ->same('passwordConfirmation'),
            TextInput::make('passwordConfirmation')->label('Confirm password')->password()->required()->dehydrated(false),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        if ($this->email === null) {
            return $schema->components([
                Text::make(__('This invitation link is invalid, already used or expired. Ask the account owner for a new one.')),
            ]);
        }

        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('accept')->footer([
                Actions::make([Action::make('accept')->label('Create my account')->submit('accept')])->fullWidth(),
            ]),
        ]);
    }

    public function accept(): void
    {
        $state = $this->form->getState();

        try {
            app(TeamInvitations::class)->accept($this->token, trim($state['name']), $state['password']);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['data.password' => $e->errors()['token'] ?? $e->getMessage()]);
        }

        Notification::make()->success()->title(__('Your account is ready'))->body(__('Sign in with your email and new password.'))->send();

        $this->redirect(filament()->getLoginUrl());
    }
}
