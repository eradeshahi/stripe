<?php

namespace App\Billing\Exports;

use App\Billing\Support\BillingContext;
use App\Models\Account;
use RuntimeException;

/** For the export jobs: run in the account and mode stored on the export row; with none, nothing is read. */
trait InExportContext
{
    protected function inExportContext(callable $fn): void
    {
        $account = $this->export instanceof TenantExport && $this->export->account_id
            ? Account::query()->find($this->export->account_id)
            : null;

        if ($account === null) {
            throw new RuntimeException("Export {$this->export->getKey()} does not belong to an account.");
        }

        app(BillingContext::class)->runAs($account, (bool) $this->export->livemode, $fn);
    }
}
