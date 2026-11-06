<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Services\MetricsService;
use App\Billing\Services\MetricsSnapshots;
use App\Billing\Services\SubscriptionService;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class MetricsSnapshotsTest extends TestCase
{
    private function subscribe(int $amount, string $currency = 'usd')
    {
        $customer = $this->makeCustomer(['email' => uniqid('c').'@example.com']);

        return $this->makeSubscription($customer, $this->makePrice(['unit_amount' => $amount, 'currency' => $currency]));
    }

    private function snapshots(): MetricsSnapshots
    {
        return app(MetricsSnapshots::class);
    }

    public function test_cached_and_fresh_values_are_identical(): void
    {
        $this->subscribe(5000);
        $this->subscribe(1500);

        $fresh = app(MetricsService::class)->overview('usd');
        $first = $this->snapshots()->overview('usd');
        $second = $this->snapshots()->overview('usd');

        $this->assertSame($fresh, $first);
        $this->assertSame($fresh, $second);
        $this->assertSame(6500, $second['mrr']);
    }

    public function test_a_subscription_change_invalidates_the_snapshot(): void
    {
        $subscription = $this->subscribe(5000);
        $this->assertSame(5000, $this->snapshots()->overview('usd')['mrr']);

        $this->subscribe(700);
        $this->assertSame(5700, $this->snapshots()->overview('usd')['mrr']);

        app(SubscriptionService::class)->cancel($subscription);
        $this->assertSame(700, $this->snapshots()->overview('usd')['mrr']);
    }

    public function test_invoice_changes_invalidate_it_too(): void
    {
        $subscription = $this->subscribe(5000);
        $before = $this->snapshots()->get('usd');

        $invoice = $subscription->latestInvoice ?? Invoice::query()->first();
        $this->assertNotNull($invoice);
        $invoice->forceFill(['description' => 'touched'])->save();

        $this->travel(5)->seconds();
        $this->assertGreaterThan($before['computed_at'], $this->snapshots()->get('usd')['computed_at']);
    }

    public function test_snapshots_are_per_currency_account_and_mode(): void
    {
        $this->subscribe(5000);
        $this->subscribe(999, 'eur');

        $this->assertSame(5000, $this->snapshots()->overview('usd')['mrr']);
        $this->assertSame(999, $this->snapshots()->overview('eur')['mrr']);

        $this->inMode(true, fn () => $this->subscribe(7000));
        $this->assertSame(5000, $this->snapshots()->overview('usd')['mrr']);
        $this->inMode(true, fn () => $this->assertSame(7000, $this->snapshots()->overview('usd')['mrr']));

        $rival = $this->createAccount('Rival');
        $this->inMode(false, fn () => $this->subscribe(123), $rival);
        $this->assertSame(5000, $this->snapshots()->overview('usd')['mrr']);
    }

    public function test_a_slightly_stale_snapshot_is_served_only_within_the_configured_window(): void
    {
        config(['billing.metrics.max_stale_seconds' => 120]);
        $this->subscribe(5000);
        $this->snapshots()->overview('usd');

        $this->subscribe(700);
        $this->assertSame(5000, $this->snapshots()->overview('usd')['mrr']);
        $this->assertSame(5700, $this->snapshots()->get('usd', allowStale: false)['data']['mrr']);

        config(['billing.metrics.max_stale_seconds' => 120]);
        $this->subscribe(300);
        $this->travel(121)->seconds();
        $this->assertSame(6000, $this->snapshots()->overview('usd')['mrr']);
    }

    public function test_the_scheduled_command_refreshes_every_account_and_mode(): void
    {
        $this->freezeSecond();
        $this->subscribe(5000);
        $rival = $this->createAccount('Rival');
        $this->inMode(true, fn () => $this->subscribe(7000), $rival);

        $this->assertSame(0, Artisan::call('billing:metrics:refresh'));
        $this->assertStringContainsString('metric snapshots', Artisan::output());

        $this->inMode(true, fn () => $this->assertSame(7000, $this->snapshots()->overview('usd')['mrr']), $rival);
        $this->assertSame(5000, $this->snapshots()->overview('usd')['mrr']);
        $this->assertSame(
            now()->getTimestamp(),
            $this->snapshots()->get('usd')['computed_at'],
        );
    }

    public function test_the_overview_says_how_old_the_numbers_are(): void
    {
        $this->subscribe(5000);
        $this->snapshots()->refresh('usd');

        $user = User::create([
            'name' => 'Owner', 'email' => 'o@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => 'owner',
        ]);
        $this->flushSession();
        $this->actingAs($user);

        $this->get('/dashboard')->assertOk()->assertSee('Updated just now');

        $this->travel(5)->minutes();
        config(['billing.metrics.max_stale_seconds' => 3600]);
        $this->subscribe(10);
        $this->get('/dashboard')->assertOk()->assertSee('Updated 5 min ago');
    }
}
