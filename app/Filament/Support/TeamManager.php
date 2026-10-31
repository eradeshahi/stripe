<?php

namespace App\Filament\Support;

use App\Billing\Enums\UserRole;
use App\Billing\Services\AuditLogger;
use App\Billing\Support\BillingContext;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Security\AccountLock;
use App\Security\PasswordConfirmation;
use App\Security\TeamInvitations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Membership of the current account: home users (users.account_id + users.role) and extra memberships
 * (account_user). Callers must already have passed the account.manage gate.
 */
class TeamManager
{
    public function __construct(
        private BillingContext $context,
        private AuditLogger $audit,
        private TeamInvitations $invitations,
        private PasswordConfirmation $confirmation,
    ) {}

    /** @return Builder<User> */
    public function members(): Builder
    {
        $id = $this->context->accountId();

        return User::query()
            ->where(fn (Builder $q) => $q->where('account_id', $id)
                ->orWhereIn('id', DB::table('account_user')->where('account_id', $id)->select('user_id')))
            ->orderBy('name');
    }

    public function roleOf(User $user): ?UserRole
    {
        return $user->roleIn($this->context->accountId());
    }

    /**
     * An existing user gets access at once; a new email gets a single-use invitation link and chooses a password.
     *
     * @return array{user: ?User, invitation: ?TeamInvitation}
     */
    public function add(string $email, UserRole $role): array
    {
        $this->confirmation->ensureRecent();

        $email = Str::lower(trim($email));
        $existing = User::query()->where('email', $email)->first();

        if ($existing && $this->roleOf($existing) !== null) {
            throw ValidationException::withMessages(['email' => 'This user is already a member of the account.']);
        }

        if ($existing === null) {
            $invitation = $this->invitations->invite($this->context->account(), $email, $role, Auth::user());
            $this->audit->record('team_member.invited', $invitation, null, ['email' => $email, 'role' => $role->value]);

            return ['user' => null, 'invitation' => $invitation];
        }

        DB::transaction(function () use ($existing, $role): void {
            if ($existing->account_id === null) {
                $existing->forceFill(['account_id' => $this->context->accountId(), 'role' => $role])->save();
            } else {
                $existing->memberships()->attach($this->context->accountId(), ['role' => $role->value]);
            }
        });

        $this->audit->record('team_member.added', $existing, null, [
            'email' => $existing->email, 'role' => $role->value, 'new_user' => false,
        ]);

        return ['user' => $existing, 'invitation' => null];
    }

    /** Owners can lift a lock caused by failed sign-ins. */
    public function unlock(User $user): void
    {
        $this->confirmation->ensureRecent();

        if ($this->roleOf($user) === null) {
            throw ValidationException::withMessages(['user' => 'This user is not a member of the account.']);
        }

        app(AccountLock::class)->unlock($user, 'owner');
        $this->audit->record('team_member.unlocked', $user);
    }

    public function changeRole(User $user, UserRole $role): void
    {
        $this->confirmation->ensureRecent();
        $current = $this->assertManageable($user);

        if ($current === $role) {
            return;
        }

        if ($current === UserRole::Owner) {
            $this->assertAnotherOwner($user);
        }

        $this->writeRole($user, $role);

        $this->audit->record('team_member.role_changed', $user, ['role' => $current->value], ['role' => $role->value]);
    }

    public function remove(User $user): void
    {
        $this->confirmation->ensureRecent();
        $current = $this->assertManageable($user);

        if ($current === UserRole::Owner) {
            $this->assertAnotherOwner($user);
        }

        $accountId = $this->context->accountId();

        DB::transaction(function () use ($user, $accountId): void {
            if ($user->account_id === $accountId) {
                $next = $user->memberships()->first();

                // Another membership becomes the new home; otherwise the user is detached and loses panel access.
                $user->forceFill($next
                    ? ['account_id' => $next->id, 'role' => $next->pivot->role]
                    : ['account_id' => null, 'role' => UserRole::Viewer]);
                $next && $user->memberships()->detach($next->id);
            } else {
                $user->memberships()->detach($accountId);
            }

            if ($user->current_account_id === $accountId) {
                $user->current_account_id = null;
            }

            $user->save();
        });

        $this->audit->record('team_member.removed', $user, ['email' => $user->email, 'role' => $current->value]);
    }

    private function assertManageable(User $user): UserRole
    {
        $role = $this->roleOf($user);

        if ($role === null) {
            throw ValidationException::withMessages(['user' => 'This user is not a member of the account.']);
        }

        if ($user->getKey() === Auth::id()) {
            throw ValidationException::withMessages(['user' => 'You cannot change or remove your own membership.']);
        }

        return $role;
    }

    private function assertAnotherOwner(User $leaving): void
    {
        $others = $this->members()->get()
            ->filter(fn (User $member) => $member->isNot($leaving) && $this->roleOf($member) === UserRole::Owner);

        if ($others->isEmpty()) {
            throw ValidationException::withMessages(['user' => 'The account must keep at least one owner.']);
        }
    }

    private function writeRole(User $user, UserRole $role): void
    {
        if ($user->account_id === $this->context->accountId()) {
            $user->forceFill(['role' => $role])->save();
        } else {
            $user->memberships()->updateExistingPivot($this->context->accountId(), ['role' => $role->value]);
        }
    }
}
