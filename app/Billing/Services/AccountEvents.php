<?php

namespace App\Billing\Services;

use App\Billing\Support\BillingContext;
use App\Billing\Support\Patch;
use App\Http\Resources\AccountResource;
use App\Models\Account;

/**
 * account.updated for the settings AccountResource exposes. Account data belongs to both modes, so the event goes to
 * the test endpoints and, once the account has (or just lost) live access, to the live ones.
 */
class AccountEvents
{
    public function __construct(private readonly BillingContext $context, private readonly EventRecorder $events) {}

    /** @return array<string, mixed> the representation to pass to updated() after the change */
    public function snapshot(Account $account): array
    {
        return (new AccountResource($account))->resolve();
    }

    /** @param  array<string, mixed>  $before  snapshot() taken before the change */
    public function updated(Account $account, array $before): void
    {
        $after = $this->snapshot($account);
        $previous = Patch::previous($before, $after);

        if ($previous === []) {
            return;
        }

        foreach ([false, true] as $livemode) {
            if ($livemode && ! $account->live_enabled && ! isset($previous['live_mode'])) {
                continue;
            }

            $this->context->runAs($account, $livemode, fn () => $this->events->recordSnapshot('account.updated', (string) $account->getKey(), $after, $previous));
        }
    }
}
