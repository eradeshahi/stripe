<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use App\Models\Account;

/** Account-level gates in front of the API: suspension and the live-mode lock. */
final class AccountAccess
{
    public static function assertApiAllowed(Account $account, bool $livemode): void
    {
        if ($account->isSuspended()) {
            throw new BillingException(
                'This account is suspended. Contact support to restore access.',
                status: 403,
                errorCode: 'account_suspended',
            );
        }

        if ($livemode) {
            self::assertLiveEnabled($account);
        }
    }

    public static function assertLiveEnabled(Account $account): void
    {
        if (! $account->live_enabled) {
            throw new BillingException(
                'Live mode is not enabled for this account yet. Request live access from the dashboard and wait for approval.',
                status: 403,
                errorCode: 'live_mode_not_enabled',
            );
        }
    }
}
