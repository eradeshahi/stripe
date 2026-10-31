<?php

namespace App\Console\Commands;

use App\Billing\Services\EntitlementService;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\Customer;
use Illuminate\Console\Command;

/** Backfill after deploy and daily safety net: a sync that failed after a commit is repaired here. */
class SyncEntitlements extends Command
{
    protected $signature = 'billing:sync-entitlements {--account= : Only this account id} {--silent-events : Update entitlements without emitting webhook events}';

    protected $description = 'Recompute every customer\'s active entitlements from their subscriptions (backfill and repair)';

    public function handle(EntitlementService $entitlements, BillingContext $context): int
    {
        $accounts = Account::query()->when($this->option('account'), fn ($q, $id) => $q->whereKey($id));

        if ($this->option('account') && ! $accounts->exists()) {
            $this->error("No such account: '{$this->option('account')}'");

            return self::FAILURE;
        }

        $changed = 0;

        $accounts->each(function (Account $account) use ($entitlements, $context, &$changed): void {
            foreach ([false, true] as $livemode) {
                $context->runAs($account, $livemode, function () use ($entitlements, &$changed): void {
                    // Keyset pagination: syncing removes customers from the candidate set, which would make offsets skip rows.
                    $entitlements->syncCandidates()->lazyById(200)->each(function (Customer $customer) use ($entitlements, &$changed): void {
                        $changed += (int) $entitlements->sync($customer, ! $this->option('silent-events'));
                    });
                });
            }
        });

        $this->info("Updated the entitlements of {$changed} customer(s).");

        return self::SUCCESS;
    }
}
