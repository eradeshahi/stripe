<?php

namespace App\Console\Commands;

use App\Billing\Import\StripeImporter;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('billing:import:stripe {account : Account id to import into} {--live : Import into live mode (needs a live Stripe key)} {--dry-run : Run the whole import, report it, then roll it back}')]
#[Description('Copy products, prices, customers and active subscriptions from a Stripe account (read only on Stripe; safe to re-run)')]
class ImportFromStripe extends Command
{
    public function handle(StripeImporter $importer, BillingContext $context): int
    {
        $account = Account::query()->find($this->argument('account'));

        if (! $account) {
            $this->error('No such account.');

            return self::FAILURE;
        }

        // From the environment or a hidden prompt, never an argument: arguments end up in shell history.
        $key = (string) (config('billing.import.stripe_key') ?: $this->secret('Stripe secret or restricted (read-only) key'));
        $live = (bool) $this->option('live');

        if (! preg_match($live ? '/^(sk|rk)_live_/' : '/^(sk|rk)_test_/', $key)) {
            $this->error('The key must be a '.($live ? 'live' : 'test').'-mode Stripe key to import into '.($live ? 'live' : 'test').' mode.');

            return self::FAILURE;
        }

        $lock = Cache::lock("stripe-import:{$account->id}:".(int) $live, 3600);

        if (! $lock->get()) {
            $this->error('An import into this account and mode is already running.');

            return self::FAILURE;
        }

        try {
            $report = $context->runAs($account, $live, fn () => $importer->run($key, (bool) $this->option('dry-run')));
        } finally {
            $lock->release();
        }

        $this->table(['Object', 'Imported', 'Already imported', 'Skipped'], collect($report['counts'])
            ->map(fn (array $c, string $object) => [$object, $c['imported'], $c['existing'], $c['skipped']])->values()->all());

        foreach ($report['skipped'] as $line) {
            $this->warn("skipped {$line}");
        }

        $this->info($this->option('dry-run')
            ? 'Dry run: nothing was saved.'
            : 'Done. Set cancel_at_period_end on the imported subscriptions in Stripe so only this engine renews them.');

        return self::SUCCESS;
    }
}
