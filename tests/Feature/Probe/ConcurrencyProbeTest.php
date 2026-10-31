<?php

namespace Tests\Feature\Probe;

use App\Billing\Services\DunningService;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\WebhookEndpointService;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Races that only show on MySQL (InnoDB REPEATABLE READ) are skipped on SQLite; run them with phpunit.mysql.xml. */
class ConcurrencyProbeTest extends TestCase
{
    private function requireMysql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Needs InnoDB snapshot and row-lock semantics.');
        }
    }

    /** Commits the test transaction so a second connection sees the data; later tests re-migrate. */
    private function shareWithSecondConnection(): void
    {
        DB::commit();
        RefreshDatabaseState::$migrated = false;
        config(['database.connections.race' => config('database.connections.'.DB::getDefaultConnection())]);
    }

    private function onSecondConnection(callable $fn): mixed
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('race');

        try {
            return $fn();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    public function test_dunning_pass_does_not_request_payment_for_an_invoice_paid_during_the_pass(): void
    {
        $this->requireMysql();
        $invoice = $this->makeSubscription(options: ['collection_method' => 'charge_automatically'])->latestInvoice;
        $invoice->update(['next_payment_request_at' => now()->subMinute()]);
        $this->shareWithSecondConnection();

        // The merchant's pay report commits after the engine's first read of the invoice, before it takes any lock.
        $connection = DB::getDefaultConnection();
        $paid = false;
        DB::listen(function (QueryExecuted $query) use ($connection, $invoice, &$paid): void {
            if (! $paid && $query->connectionName === $connection && Str::startsWith($query->sql, 'select `subscription_id` from `invoices`')) {
                $paid = true;
                $this->onSecondConnection(fn () => app(InvoiceService::class)->recordPayment(Invoice::query()->findOrFail($invoice->id), ['reference' => 'ch_race']));
            }
        });

        app(DunningService::class)->process($invoice->id);

        $this->assertTrue($paid);
        $this->assertSame(1, Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $invoice->id)->count());
    }

    public function test_recording_a_payment_locks_the_subscription_before_the_invoice(): void
    {
        $this->requireMysql();
        $invoice = $this->makeSubscription(options: ['collection_method' => 'charge_automatically'])->latestInvoice;

        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (Str::contains($query->sql, 'for update') && preg_match('/from `(\w+)`/', $query->sql, $m)) {
                $locks[] = $m[1];
            }
        });

        app(InvoiceService::class)->recordPayment($invoice, ['reference' => 'ch_order']);

        $this->assertSame('subscriptions', $locks[0] ?? null);
    }

    public function test_concurrent_secret_rotations_keep_every_returned_secret_valid(): void
    {
        $service = app(WebhookEndpointService::class);
        $endpoint = $service->create(['url' => 'https://hooks.example.com/billing', 'enabled_events' => ['*']]);
        $loadedBySecondRequest = WebhookEndpoint::query()->findOrFail($endpoint->id);

        $first = $this->postJson("/v1/webhook_endpoints/{$endpoint->id}/rotate_secret", [], $this->apiHeaders())->assertOk()->json('secret');
        $service->rotateSecret($loadedBySecondRequest, 24);

        $this->assertSame($first, $endpoint->fresh()->previous_secret);
    }
}
