<?php

namespace App\Security;

use App\Billing\Enums\UserRole;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Security\TeamInvitationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * New team members are invited by email: a single-use link that expires after security.invitation_hours, where they
 * choose their own password. Only the token's SHA-256 is stored; a new invitation replaces a pending one.
 */
final class TeamInvitations
{
    public function invite(Account $account, string $email, UserRole $role, ?User $inviter): TeamInvitation
    {
        $token = Str::random(64);
        $locale = Locale::forUser($inviter, $account);

        $invitation = DB::transaction(function () use ($account, $email, $role, $inviter, $token, $locale): TeamInvitation {
            TeamInvitation::query()->where('account_id', $account->id)->where('email', $email)->pending()
                ->update(['revoked_at' => now()]);

            return TeamInvitation::create([
                'account_id' => $account->id,
                'email' => $email,
                'role' => $role,
                'locale' => $locale,
                'token_hash' => TeamInvitation::hashToken($token),
                'invited_by' => $inviter?->getKey(),
                'expires_at' => now()->addHours((int) config('security.invitation_hours')),
            ]);
        });

        Notification::route('mail', $email)->notify(new TeamInvitationNotification(
            $account->name,
            $role->value,
            SecureUrl::route('filament.dashboard.invitations.accept', ['token' => $token]),
            $locale,
        ));

        return $invitation;
    }

    public function find(#[SensitiveParameter] string $token): ?TeamInvitation
    {
        $invitation = TeamInvitation::query()->pending()->where('token_hash', TeamInvitation::hashToken($token))->first();

        return $invitation && $this->inviterStillOwner($invitation) ? $invitation : null;
    }

    /** Pending invitations die with the inviter's ownership, so a removed or demoted owner leaves no way back in. */
    private function inviterStillOwner(TeamInvitation $invitation): bool
    {
        if ($invitation->invited_by === null) {
            return true;
        }

        return (bool) User::query()->find($invitation->invited_by)?->roleIn($invitation->account_id)?->canManageAccount();
    }

    /** Creates the user with the password they chose; the invitation is consumed in the same transaction. */
    public function accept(#[SensitiveParameter] string $token, string $name, #[SensitiveParameter] string $password): User
    {
        return DB::transaction(function () use ($token, $name, $password): User {
            $invitation = TeamInvitation::query()->pending()->where('token_hash', TeamInvitation::hashToken($token))->lockForUpdate()->first();

            if ($invitation === null || ! $this->inviterStillOwner($invitation)) {
                throw ValidationException::withMessages(['token' => 'This invitation is invalid or has expired.']);
            }

            if (User::query()->where('email', $invitation->email)->exists()) {
                throw ValidationException::withMessages(['token' => 'An account with this email already exists. Sign in and open the invitation link again.']);
            }

            $user = User::create([
                'name' => $name, 'email' => $invitation->email, 'password' => $password,
                'account_id' => $invitation->account_id, 'role' => $invitation->role, 'email_verified_at' => now(),
            ]);

            $invitation->forceFill(['accepted_at' => now()])->save();
            app(SecurityLog::class)->record('invitation_accepted', $user, ['role' => $invitation->role->value]);

            return $user;
        });
    }

    /** Whether the invited email already has a login: that person accepts while signed in (join) instead of registering. */
    public function hasLogin(TeamInvitation $invitation): bool
    {
        return User::query()->where('email', $invitation->email)->exists();
    }

    /** An existing user accepts an invitation sent to their own email, signed in as themselves. */
    public function join(#[SensitiveParameter] string $token, User $user): void
    {
        DB::transaction(function () use ($token, $user): void {
            $invitation = TeamInvitation::query()->pending()->where('token_hash', TeamInvitation::hashToken($token))->lockForUpdate()->first();

            if ($invitation === null || ! $this->inviterStillOwner($invitation) || Str::lower($user->email) !== Str::lower($invitation->email)) {
                throw ValidationException::withMessages(['token' => 'This invitation is invalid or has expired.']);
            }

            if ($user->roleIn($invitation->account_id) === null) {
                $user->account_id === null
                    ? $user->forceFill(['account_id' => $invitation->account_id, 'role' => $invitation->role])->save()
                    : $user->memberships()->attach($invitation->account_id, ['role' => $invitation->role->value]);
            }

            $invitation->forceFill(['accepted_at' => now()])->save();
            app(SecurityLog::class)->record('invitation_accepted', $user, ['role' => $invitation->role->value, 'account' => $invitation->account_id]);
        });
    }
}
