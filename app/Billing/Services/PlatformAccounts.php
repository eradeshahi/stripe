<?php

namespace App\Billing\Services;

use App\Billing\Enums\UserRole;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountAccessChanged;
use Illuminate\Support\Facades\Notification;

/**
 * Operator actions on tenants. Every method re-checks the caller is a platform admin (the panel gate is not
 * enough once Livewire actions are replayed) and writes the decision to the account's own audit log.
 */
class PlatformAccounts
{
    public function __construct(private readonly BillingContext $context, private readonly MetricsService $metrics) {}

    public function approveLive(User $admin, Account $account): void
    {
        $this->change($admin, $account, 'live_approved', 'platform.live_access_approved',
            ['live_enabled' => false], ['live_enabled' => true, 'live_approved_at' => now()]);
    }

    public function revokeLive(User $admin, Account $account): void
    {
        $this->change($admin, $account, 'live_revoked', 'platform.live_access_revoked',
            ['live_enabled' => true], ['live_enabled' => false, 'live_requested_at' => null]);
    }

    public function suspend(User $admin, Account $account, ?string $reason = null): void
    {
        $this->change($admin, $account, 'suspended', 'platform.account_suspended',
            ['suspended_at' => null], ['suspended_at' => now(), 'suspended_reason' => $reason], $reason);
    }

    public function unsuspend(User $admin, Account $account): void
    {
        $this->change($admin, $account, 'unsuspended', 'platform.account_unsuspended',
            ['suspended_at' => $account->suspended_at?->toIso8601String()], ['suspended_at' => null, 'suspended_reason' => null]);
    }

    /** @return array<string, int> live-mode MRR per currency, minor units; nothing else about the account leaks */
    public function liveMrr(Account $account): array
    {
        return $this->context->runAs($account, true, function (): array {
            $mrr = [];

            foreach ($this->metrics->currencies() as $currency) {
                $mrr[$currency] = $this->metrics->currentMrr($currency);
            }

            return array_filter($mrr);
        });
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $changes
     */
    private function change(User $admin, Account $account, string $change, string $action, array $before, array $changes, ?string $reason = null): void
    {
        abort_unless($admin->is_platform_admin, 403);

        $account->forceFill($changes)->save();

        $after = array_map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : $value, $changes);

        // The audit log is tenant-scoped (test-mode partition); the account owner sees the decision there too.
        $this->context->runAs($account, false, fn () => AuditLog::create([
            'user_id' => $admin->getKey(), 'user_email' => $admin->email, 'action' => $action,
            'object_type' => 'account', 'object_id' => $account->getKey(), 'before' => $before, 'after' => $after,
        ]));

        Notification::send(
            User::query()->where('account_id', $account->getKey())->where('role', UserRole::Owner)->get(),
            new AccountAccessChanged($account, $change, $reason),
        );
    }
}
