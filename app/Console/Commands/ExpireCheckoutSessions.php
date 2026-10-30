<?php

namespace App\Console\Commands;

use App\Billing\Services\CheckoutService;
use App\Billing\Services\PortalSessionService;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use Illuminate\Console\Command;

class ExpireCheckoutSessions extends Command
{
    protected $signature = 'billing:checkout:expire';

    protected $description = 'Expire lapsed Checkout Sessions and prune old portal sessions';

    public function handle(CheckoutService $checkout, PortalSessionService $portal, BillingContext $context): int
    {
        $expired = $checkout->expireDueEverywhere();

        Account::query()->each(function (Account $account) use ($portal, $context): void {
            foreach ([false, true] as $livemode) {
                $context->runAs($account, $livemode, fn () => $portal->prune());
            }
        });

        $this->info("Expired {$expired} checkout session(s).");

        return self::SUCCESS;
    }
}
