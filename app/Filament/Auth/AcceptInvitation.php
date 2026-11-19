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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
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

    /** The invited email already has a login: that user joins while signed in instead of choosing a password. */
    #[Locked]
    public bool $existing = false;

    public function mount(string $token): void
    {
        $this->token = $token;
        $invitation = app(TeamInvitations::class)->find($token);
        $this->email = $invitation?->email;
        $this->existing = $invitation !== null && app(TeamInvitations::class)->hasLogin($invitation);
        $this->form->fill();
    }

    public function getTitle(): string|Htmlable
    {
        return __('Join the team');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return match (true) {
            $this->email === null => null,
            $this->existing => __('This invitation is for :email.', ['email' => $this->email]),
            default => __('Choose a password for :email.', ['email' => $this->email]),
        };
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

        if ($this->existing) {
            return $schema->components($this->signedInAsInvitee()
                ? [Actions::make([Action::make('join')->label('Join the team')->action('join')])->fullWidth()]
                : [
                    Text::make(__('You already have a login. Sign in with this email, then open the invitation link again to join.')),
                    Actions::make([Action::make('login')->label('Sign in')->url(filament()->getLoginUrl())])->fullWidth(),
                ]);
        }

        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('accept')->footer([
                Actions::make([Action::make('accept')->label('Create my account')->submit('accept')])->fullWidth(),
            ]),
        ]);
    }

    private function signedInAsInvitee(): bool
    {
        return $this->email !== null && Str::lower((string) Auth::user()?->email) === Str::lower($this->email);
    }

    public function join(): void
    {
        abort_unless($this->existing && $this->signedInAsInvitee(), 403);

        try {
            app(TeamInvitations::class)->join($this->token, Auth::user());
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(__('This invitation link is invalid, already used or expired. Ask the account owner for a new one.'))->send();

            return;
        }

        Notification::make()->success()->title(__('You joined the team'))->body(__('Switch to the account from the account menu.'))->send();

        $this->redirect(filament()->getUrl());
    }

    public function accept(): void
    {
        abort_if($this->existing, 403);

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
