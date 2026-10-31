<?php

namespace Tests\Feature\Probe;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EngineScaleProbeTest extends TestCase
{
    /** Per-renewal lookups must not scan the whole tenant partition (SQLite/Postgres do not index FKs). */
    public function test_engine_hot_lookups_use_an_index_on_the_foreign_key(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Inspects SQLite query plans and catalog tables.');
        }

        foreach ([
            'subscription_items' => 'subscription_id',
            'invoice_line_items' => 'invoice_id',
            'invoices' => 'subscription_id',
            'subscriptions' => 'customer_id',
            'invoice_items' => 'customer_id',
        ] as $table => $column) {
            $plan = $this->plan("select * from \"{$table}\" where \"{$column}\" = ? and \"account_id\" = ? and \"livemode\" = ?", ['x', 'acct', 0]);
            $this->assertStringContainsString("{$column}=?", $plan, "{$table}.{$column} lookup: {$plan}");
        }
    }

    /** billing:webhooks:prune cascades into deliveries and attempts once per deleted row. */
    public function test_event_prune_cascade_lookups_are_indexed(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Inspects SQLite query plans and catalog tables.');
        }

        $this->assertStringContainsString('event_id=?', $this->plan('select * from "webhook_deliveries" where "event_id" = ?', ['evt']));
        $this->assertStringContainsString('webhook_delivery_id=?', $this->plan('select * from "webhook_delivery_attempts" where "webhook_delivery_id" = ?', ['whd']));
    }

    public function test_list_pages_do_not_sort_the_whole_tenant_partition(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Inspects SQLite query plans and catalog tables.');
        }

        foreach (['/v1/events' => 'events', '/v1/invoices' => 'invoices'] as $uri => $table) {
            $queries = [];
            DB::listen(function ($q) use (&$queries, $table) {
                str_contains($q->sql, "from \"{$table}\"") && str_contains($q->sql, 'order by') && $queries[] = $q;
            });

            $this->getJson($uri, $this->apiHeaders())->assertOk();

            $this->assertNotEmpty($queries, $uri);
            $plan = $this->plan($queries[0]->sql, $queries[0]->bindings);
            $this->assertStringNotContainsString('TEMP B-TREE FOR ORDER BY', $plan, "{$uri}: {$plan}");
        }
    }

    public function test_invoice_and_subscription_lists_do_not_lazy_load_per_row(): void
    {
        $price = $this->makePrice();
        foreach (range(1, 3) as $i) {
            $this->makeSubscription($this->makeCustomer(['email' => "c{$i}@example.com"]), $price);
        }

        $count = function (string $uri, string $table): int {
            $n = 0;
            DB::listen(function ($q) use (&$n, $table) {
                str_contains($q->sql, "from \"{$table}\"") && $n++;
            });
            $this->getJson($uri, $this->apiHeaders())->assertOk()->assertJsonCount(3, 'data');

            return $n;
        };

        $this->assertLessThanOrEqual(1, $count('/v1/invoices', 'invoice_line_items'));
        $this->assertLessThanOrEqual(1, $count('/v1/subscriptions', 'customers'));
        $this->assertLessThanOrEqual(1, $count('/v1/invoices?expand[]=payments&expand[]=customer', 'invoice_payments'));
        $this->assertLessThanOrEqual(1, $count('/v1/subscriptions?expand[]=latest_invoice&expand[]=customer', 'invoice_line_items'));
    }

    /** A killed run must not leave the overlap mutex blocking billing for the default 24 hours. */
    public function test_scheduled_engine_lock_does_not_outlive_a_crashed_run_for_a_day(): void
    {
        $this->app->make(Kernel::class)->all();

        foreach (['billing:advance', 'billing:webhooks:dispatch-due'] as $command) {
            $event = collect($this->app->make(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, $command));
            $this->assertNotNull($event, $command);
            $this->assertLessThanOrEqual(15, $event->expiresAt, "{$command} overlap lock expires after {$event->expiresAt} minutes");
        }
    }

    private function plan(string $sql, array $bindings): string
    {
        return collect(DB::select('explain query plan '.$sql, $bindings))->pluck('detail')->implode(' | ');
    }
}
