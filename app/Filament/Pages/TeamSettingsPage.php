<?php

namespace App\Filament\Pages;

use App\Billing\Enums\UserRole;
use App\Billing\Support\Locale;
use App\Filament\Support\NavGroups;
use App\Filament\Support\TeamManager;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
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
        return $schema->components([EmbeddedTable::make()]);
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
            ])
            ->recordActions([
                Action::make('changeRole')->label('Change role')->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (User $user) => ! $self($user))
                    ->schema(fn () => [$this->roleSelect()])
                    ->fillForm(fn (User $user) => ['role' => $manager->roleOf($user)?->value])
                    ->action(fn (User $user, array $data) => $this->guarded(
                        fn () => $manager->changeRole($user, UserRole::from($data['role'])),
                        'Role updated',
                    )),
                Action::make('remove')->label('Remove')->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->visible(fn (User $user) => ! $self($user))
                    ->requiresConfirmation()
                    ->modalDescription(__('They lose access to this account immediately.'))
                    ->action(fn (User $user) => $this->guarded(fn () => $manager->remove($user), 'Member removed')),
            ]);
    }

    public function addMemberAction(): Action
    {
        return Action::make('addMember')->label('Add member')->icon(Heroicon::OutlinedUserPlus)
            ->modalHeading(__('Add a team member'))
            ->modalDescription(__('A new user gets a random password that is shown once. An existing user is given access to this account.'))
            ->schema([
                TextInput::make('email')->email()->required()->maxLength(255),
                TextInput::make('name')->maxLength(255)->helperText(__('Only used for new users.')),
                $this->roleSelect()->default(UserRole::Viewer->value),
            ])
            ->action(function (array $data): void {
                $result = $this->guarded(fn () => app(TeamManager::class)->add($data['email'], $data['name'] ?? null, UserRole::from($data['role'])));

                if ($result === null) {
                    return;
                }

                if ($result['password'] === null) {
                    Notification::make()->success()->title(__('Member added'))->send();

                    return;
                }

                $this->replaceMountedAction('reveal', ['email' => $result['user']->email, 'password' => $result['password']]);
            });
    }

    public function revealAction(): Action
    {
        return Action::make('reveal')
            ->modalHeading(__('Share these sign-in details'))
            ->modalContent(fn (array $arguments) => view('filament.settings.password-reveal', [
                'email' => $arguments['email'] ?? '', 'password' => $arguments['password'] ?? '',
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Done'));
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

        $success && Notification::make()->success()->title($success)->send();

        return $result ?? true;
    }
}
