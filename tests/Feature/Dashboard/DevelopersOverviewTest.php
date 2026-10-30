<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Billing\Services\DeveloperMetrics;
use App\Billing\Services\MetricsService;
use App\Filament\Widgets\Overview\ArAging;
use App\Filament\Widgets\Overview\DeveloperStats;
use App\Filament\Widgets\Overview\FailingEndpoints;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\RequestLog;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Livewire\Livewire;
use Tests\TestCase;

class DevelopersOverviewTest extends TestCase
{
    private function signIn(UserRole $role): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
        $this->actingAs($user);

        return $user;
    }

    private function log(string $id, ?string $accountId, bool $live, int $status, $at = null): void
    {
        RequestLog::create([
            'id' => $id, 'account_id' => $accountId, 'livemode' => $live, 'method' => 'GET', 'path' => '/v1/customers',
            'status' => $status, 'duration_ms' => 10, 'created_at' => $at ?? now(), 'updated_at' => $at ?? now(),
        ]);
    }

    private function openInvoice(int $remaining, $dueDate, string $status = 'open'): Invoice
    {
        return Invoice::create([
            'customer_id' => $this->makeCustomer()->id, 'status' => $status, 'billing_reason' => 'manual', 'collection_method' => 'send_invoice',
            'currency' => 'usd', 'amount_due' => $remaining, 'amount_remaining' => $remaining, 'due_date' => $dueDate,
        ]);
    }

    public function test_request_counts_are_tenant_isolated_and_windowed(): void
    {
        $this->travelTo('2026-03-10 12:00:00');
        $mine = $this->billingAccount()->id;
        $rival = $this->createAccount('Rival')->id;

        $this->log('req_ok', $mine, false, 200);
        $this->log('req_4xx', $mine, false, 404);
        $this->log('req_5xx', $mine, false, 500);
        $this->log('req_old', $mine, false, 200, now()->subDays(3));
        $this->log('req_live', $mine, true, 500);
        $this->log('req_rival', $rival, false, 500);
        $this->log('req_anon', null, false, 401);

        $metrics = app(DeveloperMetrics::class);
        $day = $metrics->apiRequests('24h');
        $week = $metrics->apiRequests('7d');

        $this->assertSame([3, 1, 1, 66.7], [$day['total'], $day['client_errors'], $day['server_errors'], $day['error_rate']]);
        $this->assertSame(4, $week['total']);

        $this->signIn(UserRole::Viewer);
        Livewire::test(DeveloperStats::class)->assertSee('API requests')->assertSee('66.7%');
        $this->get('/dashboard/developers-overview')->assertOk()->assertSee('Developers overview');
    }

    public function test_failing_and_disabled_endpoints_are_listed_without_leaking_other_accounts(): void
    {
        $endpoint = fn (string $path, array $extra = []) => WebhookEndpoint::create($extra + ['url' => "https://a.test/{$path}", 'secret' => 'whsec_x', 'enabled_events' => ['*']]);
        $failing = $endpoint('failing', ['first_failure_at' => now()->subHours(2)]);
        $disabled = $endpoint('disabled', ['status' => 'disabled', 'disabled_reason' => 'failing']);
        $healthy = $endpoint('healthy');
        $rival = $this->inMode(false, fn () => WebhookEndpoint::create(['url' => 'https://b.test/hook', 'secret' => 'whsec_b', 'enabled_events' => ['*'], 'status' => 'disabled']), $this->createAccount('Rival'));

        $event = Event::create(['type' => 'customer.created', 'object_id' => 'cus_x', 'data' => []]);
        foreach (['failed', 'failed', 'succeeded'] as $status) {
            WebhookDelivery::create(['webhook_endpoint_id' => $failing->id, 'event_id' => $event->id, 'status' => $status, 'attempts' => 1]);
        }

        $health = app(DeveloperMetrics::class)->endpointHealth('24h');
        $this->assertSame([$disabled->id, $failing->id], $health->keys()->all());
        $this->assertSame(2, $health[$failing->id]['failed']);
        $this->assertSame(['succeeded' => 1, 'failed' => 2, 'pending' => 0], app(DeveloperMetrics::class)->webhookDeliveries('24h'));

        $this->signIn(UserRole::Viewer);
        Livewire::test(FailingEndpoints::class)
            ->assertSee('https://a.test/failing')->assertSee('Disabled (failing)')
            ->assertDontSee('https://a.test/healthy')->assertDontSee($rival->url);
    }

    public function test_ar_aging_buckets_use_days_past_due_date(): void
    {
        $this->travelTo('2026-06-30 12:00:00');
        $due = fn (int $days) => now()->subDays($days);

        $this->openInvoice(100, now()->addDays(5));
        $this->openInvoice(200, null);
        $this->openInvoice(300, now()->subHours(3));
        $this->openInvoice(400, $due(30));
        $this->openInvoice(500, $due(31));
        $this->openInvoice(600, $due(60));
        $this->openInvoice(700, $due(61));
        $this->openInvoice(800, $due(90));
        $this->openInvoice(900, $due(91));
        $this->openInvoice(5000, $due(40), 'paid');
        $this->openInvoice(5000, $due(40), 'void');
        $this->inMode(false, fn () => $this->openInvoice(7000, $due(100)), $this->createAccount('Rival'));

        $aging = app(MetricsService::class)->arAging('usd');
        $byKey = array_column($aging['buckets'], null, 'key');

        $this->assertSame([300, 700, 1100, 1500, 900], [
            $byKey['current']['amount'], $byKey['1_30']['amount'], $byKey['31_60']['amount'], $byKey['61_90']['amount'], $byKey['90_plus']['amount'],
        ]);
        $this->assertSame([9, 4500], [$aging['invoices'], $aging['total']]);

        $this->travelTo('2026-07-30 12:00:00');
        $this->assertSame(1, array_column(app(MetricsService::class)->arAging('usd')['buckets'], null, 'key')['current']['invoices']);

        $this->signIn(UserRole::Viewer);
        Livewire::test(ArAging::class)->assertSee('Over 90 days')->assertSee('Trial conversion');
    }
}
