<?php

namespace Tests\Feature\Platform;

use App\Billing\Enums\UserRole;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\Invoice;
use App\Models\User;
use Tests\TestCase;

class AccountCommandsTest extends TestCase
{
    public function test_billing_account_creates_owner_and_both_keys(): void
    {
        $this->artisan('billing:account', ['name' => 'Globex', 'email' => 'boss@globex.test'])
            ->expectsOutputToContain('sk_test_')
            ->expectsOutputToContain('sk_live_')
            ->assertSuccessful();

        $account = Account::query()->where('name', 'Globex')->firstOrFail();
        $this->assertSame(UserRole::Owner, User::query()->where('email', 'boss@globex.test')->first()->role);
        $this->assertSame([false, true], ApiKey::query()->where('account_id', $account->id)->orderBy('livemode')->pluck('livemode')->all());
    }

    public function test_the_engine_runs_for_every_account_and_mode(): void
    {
        $mine = $this->makeSubscription();
        $live = $this->inMode(true, fn () => $this->makeSubscription());
        $other = $this->createAccount();
        $theirs = $this->inMode(false, fn () => $this->makeSubscription(), $other);

        $this->travel(32)->days();
        $this->artisan('billing:advance')->assertSuccessful();

        foreach ([[$mine, $this->billingAccount(), false], [$live, $this->billingAccount(), true], [$theirs, $other, false]] as [$subscription, $account, $mode]) {
            $this->inMode($mode, function () use ($subscription) {
                $this->assertSame(2, Invoice::query()->where('subscription_id', $subscription->id)->count());
            }, $account);
        }
    }
}
