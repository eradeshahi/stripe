<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\TranslatesPageLabels;
use App\Filament\Support\NavGroups;
use App\Filament\Support\SensitiveAction;
use App\Models\User;
use App\Notifications\Security\SecurityAlert;
use App\Security\PasswordConfirmation;
use App\Security\SecurityLog;
use App\Security\UserSessions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/** The signed-in user's own security: two-factor status, active sessions, recent sign-ins, known devices. */
class SecurityPage extends Page
{
    use TranslatesPageLabels;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Security';

    protected static ?string $slug = 'security';

    public function getTitle(): string|Htmlable
    {
        return __('Security');
    }

    public function content(Schema $schema): Schema
    {
        /** @var User $user */
        $user = Auth::user();

        return $schema->components([
            View::make('filament.security.overview')->viewData([
                'user' => $user,
                'sessions' => app(UserSessions::class)->list($user),
                'events' => $user->securityEvents()->latest('id')->limit(20)->get(),
                'devices' => $user->devices()->latest('last_seen_at')->limit(20)->get(),
                'profileUrl' => filament()->getProfileUrl(),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [$this->logoutOtherSessionsAction()];
    }

    public function logoutOtherSessionsAction(): Action
    {
        return SensitiveAction::protect(Action::make('logoutOtherSessions'))
            ->label('Log out other sessions')->icon(Heroicon::OutlinedArrowRightStartOnRectangle)->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Every other browser signed in to your account is signed out. This one stays signed in.'))
            ->action(function (): void {
                app(PasswordConfirmation::class)->ensureRecent();

                /** @var User $user */
                $user = Auth::user();
                app(UserSessions::class)->invalidateOthers($user);
                app(SecurityLog::class)->record('sessions_revoked', $user);
                $user->notify(new SecurityAlert(SecurityAlert::SESSIONS_REVOKED, request()->ip(), request()->userAgent()));

                Notification::make()->success()->title(__('Other sessions signed out'))->send();
            });
    }
}
