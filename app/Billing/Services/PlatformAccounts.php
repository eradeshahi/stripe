<?php

namespace App\Billing\Services;

use App\Billing\Enums\UserRole;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountAccessChanged;
use App\Security\PasswordConfirmation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Operator actions on tenants. Every method re-checks the caller is a platform admin (the panel gate is not
 * enough once Livewire actions are replayed) and writes the decision to the account's own audit log.
 * Each change is a guarded transition: a replay or a second admin acting concurrently is a no-op (returns false).
 */
class PlatformAccounts
{
    public function __construct(private readonly BillingContext $context, private readonly MetricsService $metrics, private readonly MetricsSnapshots $snapshots, private readonly AccountEvents $accountEvents) {}

    public function approveLive(User $admin, Account $account): bool
    {
        return $this->change($admin, $account, 'live_approved', 'platform.live_access_approved',
            fn (Builder $q) => $q->where('live_enabled', false), ['live_enabled' => true, 'live_approved_at' => now()]);
    }

    public function revokeLive(User $admin, Account $account): bool
    {
        return $this->change($admin, $account, 'live_revoked', 'platform.live_access_revoked',
            fn (Builder $q) => $q->where('live_enabled', true), ['live_enabled' => false, 'live_requested_at' => null]);
    }

    public function suspend(User $admin, Account $account, ?string $reason = null): bool
    {
        return $this->change($admin, $account, 'suspended', 'platform.account_suspended',
            fn (Builder $q) => $q->whereNull('suspended_at'), ['suspended_at' => now(), 'suspended_reason' => $reason], $reason);
    }

    public function unsuspend(User $admin, Account $account): bool
    {
        return $this->change($admin, $account, 'unsuspended', 'platform.account_unsuspended',
            fn (Builder $q) => $q->whereNotNull('suspended_at'), ['suspended_at' => null, 'suspended_reason' => null]);
    }

    /**
     * Live-mode MRR per currency (minor units) for a page of accounts in a constant number of queries; nothing
     * else about the accounts leaks. Read from the metrics snapshots (`billing:metrics:refresh`, at most one refresh
     * old); only accounts without a snapshot are computed live, in one batch.
     *
     * @param  iterable<Account>  $accounts
     * @return array<string, array<string, int>> account id => currency => MRR
     */
    public function liveMrrFor(iterable $accounts): array
    {
        $ids = collect($accounts)->map(fn (Account $a) => (string) $a->getKey())->all();
        $byAccount = $this->snapshots->platformMrr($ids);
        $pending = array_values(array_diff($ids, array_keys($byAccount)));

        if ($pending !== []) {
            $byAccount += $this->metrics->liveMrrForAccounts($pending);
        }

        return collect($ids)->mapWithKeys(fn (string $id) => [$id => $byAccount[$id] ?? []])->all();
    }

    /** Owners by home account or by membership. */
    public static function owners(Account $account): Collection
    {
        return User::query()
            ->where(fn (Builder $q) => $q->where('account_id', $account->getKey())->where('role', UserRole::Owner))
            ->orWhereHas('memberships', fn (Builder $q) => $q->whereKey($account->getKey())->where('account_user.role', UserRole::Owner->value))
            ->get();
    }

    /**
     * @param  \Closure(Builder): Builder  $precondition
     * @param  array<string, mixed>  $changes
     */
    private function change(User $admin, Account $account, string $change, string $action, \Closure $precondition, array $changes, ?string $reason = null): bool
    {
        abort_unless($admin->is_platform_admin, 403);
        app(PasswordConfirmation::class)->ensureRecent();

        $applied = DB::transaction(function () use ($admin, $account, $action, $precondition, $changes): bool {
            $current = $precondition(Account::query()->whereKey($account->getKey()))->lockForUpdate()->first();

            if ($current === null) {
                return false;
            }

            $before = array_map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : $value,
                array_intersect_key($current->only(array_keys($changes)), $changes));

            $snapshot = $this->accountEvents->snapshot($current);
            $current->forceFill($changes)->save();

            $after = array_map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : $value, $changes);

            // The audit log is tenant-scoped (test-mode partition); the account owner sees the decision there too.
            $this->context->runAs($current, false, fn () => AuditLog::create([
                'user_id' => $admin->getKey(), 'user_email' => $admin->email, 'action' => $action,
                'object_type' => 'account', 'object_id' => $current->getKey(), 'before' => $before, 'after' => $after,
            ]));

            $this->accountEvents->updated($current, $snapshot);

            return true;
        });

        $account->refresh();

        if ($applied) {
            Notification::send(self::owners($account), new AccountAccessChanged($account, $change, $reason));
        }

        return $applied;
    }
}
