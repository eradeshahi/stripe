<?php

namespace Tests\Support;

use App\Models\User;
use App\Security\PasswordConfirmation;
use App\Security\UserSessions;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * actingAs() signs a dashboard user in as if they had passed the real login: MFA enrolled when their role needs it,
 * password just confirmed, live mode unlocked. Security tests set $strictDashboardSecurity to get a bare session.
 */
trait InteractsWithDashboardSecurity
{
    protected bool $strictDashboardSecurity = false;

    public function actingAs(Authenticatable $user, $guard = null)
    {
        if ($user instanceof User && ! $this->strictDashboardSecurity) {
            $this->satisfyDashboardSecurity($user);
        }

        return parent::actingAs($user, $guard);
    }

    protected function satisfyDashboardSecurity(User $user): void
    {
        if (! $user->hasMultiFactor() && $user->requiresMultiFactor()) {
            $user->forceFill(['app_authentication_secret' => app(AppAuthentication::class)->generateSecret()])->saveQuietly();
        }

        $this->withSession([
            UserSessions::STARTED_AT => now()->getTimestamp(),
            UserSessions::LAST_ACTIVITY => now()->getTimestamp(),
            PasswordConfirmation::SESSION_KEY => now()->getTimestamp(),
            'security.live_confirmed' => true,
        ]);
    }
}
