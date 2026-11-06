<?php

namespace App\Filament\Pages;

use App\Billing\Enums\UserRole;
use App\Billing\Support\Locale;
use App\Filament\Support\NavGroups;
use App\Filament\Support\SensitiveAction;
use App\Filament\Support\TeamManager;
use App\Models\TeamInvitation;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class TeamSettingsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Team';

    protected static ?string $slug = 'team';

    public static function getNavigationLabel(): string
    {
        return __('Team');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('account.manage');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Team');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
            Section::make(__('Pending invitations'))
                ->description(__('Links expire after :hours hours and work once.', ['hours' => config('security.invitation_hours')]))
                ->schema([View::make('filament.team.invitations')]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [$this->addMemberAction()];
    }

    public function table(Table $table): Table
    {
        $manager = app(TeamManager::class);
        $self = fn (User $user) => $user->getKey() === Auth::id();

        return $table
            ->query(fn () => $manager->members())
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->description(fn (User $user) => $self($user) ? __('You') : null),
                TextColumn::make('email'),
                TextColumn::make('role')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->state(fn (User $user) => $manager->roleOf($user)?->value),
                TextColumn::make('security')->label('Security')->badge()
                    ->state(fn (User $user) => $user->isLocked() ? 'Locked' : ($user->hasMultiFactor() ? '2FA on' : '2FA off'))
                    ->formatStateUsing(fn (string $state) => __($state))
                    ->formatStateUsing(fn (string $state) => __($state))
                    ->formatStateUsing(fn (string $state) => __($state))
                    ->color(fn (string $state) => match ($state) {
                        'Locked' => 'danger', '2FA on' => 'success', default => 'gray',
                    }),
            ])
            ->recordActions([
                SensitiveAction::protect(Action::make('changeRole'), fn () => [$this->roleSelect()])
                    ->label('Change role')->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (User $user) => ! $self($user))
                    ->fillForm(fn (User $user) => ['role' => $manager->roleOf($user)?->value])
                    ->action(fn (User $user, array $data) => $this->guarded(
                        fn () => $manager->changeRole($user, UserRole::from($data['role'])),
                        'Role updated',
                    )),
                SensitiveAction::protect(Action::make('unlock'))->label('Unlock')->icon(Heroicon::OutlinedLockOpen)
                    ->visible(fn (User $user) => $user->isLocked())
                    ->requiresConfirmation()
                    ->modalDescription(__('The account was locked after repeated failed sign-ins. Unlock it only if you know the attempts were theirs.'))
                    ->action(fn (User $user) => $this->guarded(fn () => $manager->unlock($user), 'Member unlocked')),
                SensitiveAction::protect(Action::make('remove'))->label('Remove')->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->visible(fn (User $user) => ! $self($user))
                    ->requiresConfirmation()
                    ->modalDescription(__('They lose access to this account immediately.'))
                    ->action(fn (User $user) => $this->guarded(fn () => $manager->remove($user), 'Member removed')),
            ]);
    }

    public function addMemberAction(): Action
    {
        return SensitiveAction::protect(Action::make('addMember'), [
            TextInput::make('email')->email()->required()->maxLength(255),
            $this->roleSelect()->default(UserRole::Viewer->value),
        ])
            ->label('Add member')->icon(Heroicon::OutlinedUserPlus)
            ->modalHeading(__('Add a team member'))
            ->modalDescription('A new email gets a single-use invitation link (valid '.config('security.invitation_hours').' hours) and chooses their own password. An existing user is given access to this account at once.')
            ->action(function (array $data): void {
                $result = $this->guarded(fn () => app(TeamManager::class)->add($data['email'], UserRole::from($data['role'])));

                if ($result === null) {
                    return;
                }

                $result['invitation'] !== null
                    ? Notification::make()->success()->title(__('Invitation sent'))->body(__('We emailed an invitation link to :email.', ['email' => $result['invitation']->email]))->send()
                    : Notification::make()->success()->title(__('Member added'))->send();
            });
    }

    public function resendInvitationAction(): Action
    {
        return SensitiveAction::protect(Action::make('resendInvitation'))
            ->label('Resend')->icon(Heroicon::OutlinedEnvelope)->size('sm')->color('gray')
            ->requiresConfirmation()
            ->modalDescription('A new single-use link is emailed and the previous one stops working.')
            ->action(fn (Action $action) => $this->guarded(
                fn () => app(TeamManager::class)->resendInvitation($this->invitation($action)),
                'Invitation resent',
            ));
    }

    public function revokeInvitationAction(): Action
    {
        return SensitiveAction::protect(Action::make('revokeInvitation'))
            ->label('Revoke')->icon(Heroicon::OutlinedXMark)->size('sm')->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('The invitation link stops working immediately.'))
            ->action(fn (Action $action) => $this->guarded(
                fn () => app(TeamManager::class)->revokeInvitation($this->invitation($action)),
                'Invitation revoked',
            ));
    }

    private function invitation(Action $action): TeamInvitation
    {
        return TeamInvitation::query()
            ->where('account_id', app(TeamManager::class)->accountId())
            ->findOrFail($action->getArguments()['invitation'] ?? null);
    }

    private function roleSelect(): Select
    {
        return Select::make('role')->required()->options([
            UserRole::Owner->value => __('Owner - everything, including team and account'),
            UserRole::Admin->value => __('Admin - billing and settings'),
            UserRole::Developer->value => __('Developer - API keys and webhooks'),
            UserRole::Viewer->value => __('Viewer - read only'),
        ]);
    }

    /** Runs a membership change; rule violations become a notification instead of an error page. */
    private function guarded(callable $change, ?string $success = null): mixed
    {
        Gate::authorize('account.manage');

        try {
            $result = $change();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return null;
        }

        $success && Notification::make()->success()->title(__($success))->send();

        return $result ?? true;
    }
}
