<?php

namespace App\Console\Commands;

use App\Billing\Services\SandboxReset;
use App\Models\Account;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('billing:sandbox:reset {--account= : Reset this account now, whatever its schedule}')]
#[Description('Delete the test-mode (sandbox) data of every account whose reset is due; setup is kept')]
class ResetSandboxes extends Command
{
    public function handle(SandboxReset $sandbox): int
    {
        if ($id = $this->option('account')) {
            $account = Account::query()->find($id);

            if (! $account) {
                $this->error("No account {$id}.");

                return self::FAILURE;
            }

            return $this->resetOne($sandbox, $account) ? self::SUCCESS : self::FAILURE;
        }

        $count = 0;

        Account::query()->lazyById(100)->each(function (Account $account) use ($sandbox, &$count): void {
            // One account's failure must not keep the accounts after it from their reset.
            try {
                if ($sandbox->isDue($account) && $this->resetOne($sandbox, $account)) {
                    $count++;
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("{$account->id}: reset failed.");
            }
        });

        $this->info("Reset {$count} sandbox(es).");

        return self::SUCCESS;
    }

    private function resetOne(SandboxReset $sandbox, Account $account): bool
    {
        $deleted = $sandbox->reset($account);

        if ($deleted === null) {
            $this->warn("{$account->id}: a reset is already running.");

            return false;
        }

        $this->line("{$account->id}: deleted ".array_sum($deleted).' test-mode rows.');

        return true;
    }
}
