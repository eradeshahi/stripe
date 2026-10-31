<?php

namespace App\Filament\Support;

use App\Billing\Enums\UserRole;
use App\Billing\Services\AuditLogger;
use App\Billing\Support\BillingContext;
use App\Models\User;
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
    public function __construct(private BillingContext $context, private AuditLogger $audit) {}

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

    /** @return array{user: User, password: ?string} the password is set only for newly created users */
    public function add(string $email, ?string $name, UserRole $role): array
    {
        $email = Str::lower(trim($email));
        $existing = User::query()->where('email', $email)->first();

        if ($existing && $this->roleOf($existing) !== null) {
            throw ValidationException::withMessages(['email' => __('This user is already a member of the account.')]);
        }

        $password = null;

        $user = DB::transaction(function () use ($existing, $email, $name, $role, &$password): User {
            if ($existing === null) {
                $password = Str::password(16, symbols: false);

                return User::create([
                    'name' => $name ?: Str::before($email, '@'), 'email' => $email, 'password' => $password,
                    'account_id' => $this->context->accountId(), 'role' => $role,
                ]);
            }

            if ($existing->account_id === null) {
                $existing->forceFill(['account_id' => $this->context->accountId(), 'role' => $role])->save();
            } else {
                $existing->memberships()->attach($this->context->accountId(), ['role' => $role->value]);
            }

            return $existing;
        });

        $this->audit->record('team_member.added', $user, null, [
            'email' => $user->email, 'role' => $role->value, 'new_user' => $password !== null,
        ]);

        return ['user' => $user, 'password' => $password];
    }

    public function changeRole(User $user, UserRole $role): void
    {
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
            throw ValidationException::withMessages(['user' => __('This user is not a member of the account.')]);
        }

        if ($user->getKey() === Auth::id()) {
            throw ValidationException::withMessages(['user' => __('You cannot change or remove your own membership.')]);
        }

        return $role;
    }

    private function assertAnotherOwner(User $leaving): void
    {
        $others = $this->members()->get()
            ->filter(fn (User $member) => $member->isNot($leaving) && $this->roleOf($member) === UserRole::Owner);

        if ($others->isEmpty()) {
            throw ValidationException::withMessages(['user' => __('The account must keep at least one owner.')]);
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
