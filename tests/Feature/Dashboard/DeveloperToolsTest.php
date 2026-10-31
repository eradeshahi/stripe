<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Billing\Jobs\DeliverWebhook;
use App\Billing\Services\EventRecorder;
use App\Billing\Services\WebhookEndpointService;
use App\Billing\Support\BillingContext;
use App\Filament\Resources\ApiKeys\ApiKeyManager;
use App\Filament\Resources\Events\Pages\ManageEvents;
use App\Filament\Resources\RequestLogs\Pages\ManageRequestLogs;
use App\Filament\Resources\WebhookDeliveries\Pages\ManageWebhookDeliveries;
use App\Filament\Resources\WebhookEndpoints\Pages\ManageWebhookEndpoints;
use App\Filament\Resources\WebhookEndpoints\WebhookEndpointManager;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\RequestLog;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class DeveloperToolsTest extends TestCase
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

    private function endpoint(string $url = 'https://hooks.example.com/billing'): WebhookEndpoint
    {
        return app(WebhookEndpointService::class)->create(['url' => $url, 'enabled_events' => ['*']]);
    }

    public function test_webhook_pages_load_and_developer_manages_endpoints(): void
    {
        Queue::fake();
        $this->signIn(UserRole::Developer);
        $other = $this->inMode(false, fn () => $this->endpoint('https://rival.example.com/hook'), $this->createAccount('Rival'));

        foreach (['webhook-endpoints', 'events', 'webhook-deliveries', 'request-logs'] as $path) {
            $this->get("/dashboard/{$path}")->assertOk();
        }

        Livewire::test(ManageWebhookEndpoints::class)
            ->mountAction('createEndpoint')
            ->fillForm(['url' => 'https://hooks.example.com/new', 'enabled_events' => ['invoice.*', 'customer.created']])
            ->callMountedAction()
            ->assertActionMounted('reveal');

        $endpoint = WebhookEndpoint::query()->firstOrFail();
        $this->assertStringStartsWith('whsec_', $endpoint->secret);
        $page = Livewire::test(ManageWebhookEndpoints::class)
            ->assertCanSeeTableRecords([$endpoint])->assertCanNotSeeTableRecords([$other]);

        $page->unmountAction()->callTableAction('rotateSecret', $endpoint, ['expire_in_hours' => 6]);
        $this->assertTrue($endpoint->fresh()->previousSecretActive());

        $page->unmountAction()->callTableAction('sendTest', $endpoint);
        $this->assertSame(1, Event::query()->where('type', 'test.webhook')->count());
        Queue::assertPushed(DeliverWebhook::class);

        $page->callTableAction('toggle', $endpoint);
        $this->assertSame('disabled', $endpoint->fresh()->status);

        Livewire::test(ManageWebhookEndpoints::class)
            ->mountAction('createEndpoint')
            ->fillForm(['url' => 'https://127.0.0.1/hook', 'enabled_events' => ['*']])
            ->callMountedAction();
        $this->assertSame(1, WebhookEndpoint::query()->count());

        $actions = AuditLog::query()->pluck('action')->all();
        $this->assertContains('webhook_endpoint.secret_rotated', $actions);
        $this->assertContains('webhook_endpoint.test_sent', $actions);
        $this->assertDoesNotMatchRegularExpression('/whsec_/', json_encode(AuditLog::all()->toArray()));
    }

    public function test_events_and_deliveries_can_be_inspected_and_resent(): void
    {
        Queue::fake();
        $this->signIn(UserRole::Admin);
        $endpoint = $this->endpoint();
        $event = app(EventRecorder::class)->record('customer.created', $this->makeCustomer());
        $delivery = WebhookDelivery::query()->where('event_id', $event->id)->firstOrFail();

        Livewire::test(ManageEvents::class)
            ->assertCanSeeTableRecords([$event])
            ->filterTable('type', ['invoice.paid'])->assertCanNotSeeTableRecords([$event])
            ->resetTableFilters()
            ->callTableAction('view', $event)
            ->assertSee('customer.created');

        Livewire::test(ManageWebhookDeliveries::class)
            ->assertCanSeeTableRecords([$delivery])
            ->callTableAction('resend', $delivery);

        $this->assertSame(2, WebhookDelivery::query()->where('event_id', $event->id)->count());
        $this->assertSame(1, WebhookDelivery::query()->where('trigger', 'manual')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'event.resent', 'object_id' => $event->id]);
        $this->assertSame($endpoint->id, WebhookDelivery::query()->where('trigger', 'manual')->first()->webhook_endpoint_id);
    }

    public function test_viewer_can_read_but_not_mutate(): void
    {
        Queue::fake();
        $endpoint = $this->endpoint();
        $event = app(EventRecorder::class)->record('customer.created', $this->makeCustomer());
        $delivery = WebhookDelivery::query()->firstOrFail();
        $this->signIn(UserRole::Viewer);

        Livewire::test(ManageWebhookEndpoints::class)
            ->assertCanSeeTableRecords([$endpoint])
            ->assertActionHidden('createEndpoint')
            ->assertTableActionHidden('edit', $endpoint)
            ->assertTableActionHidden('rotateSecret', $endpoint)
            ->assertTableActionHidden('delete', $endpoint);

        Livewire::test(ManageWebhookDeliveries::class)->assertTableActionHidden('resend', $delivery);
        Livewire::test(ManageEvents::class)->assertTableActionHidden('resend', $event);

        $this->expectException(AuthorizationException::class);
        app(WebhookEndpointManager::class)->delete($endpoint);
    }

    public function test_a_viewer_cannot_mint_api_keys_through_the_manager(): void
    {
        $this->signIn(UserRole::Viewer);
        app(BillingContext::class)->activate($this->billingAccount(), false);

        $this->expectException(AuthorizationException::class);
        app(ApiKeyManager::class)->create('sneaky', ApiKey::SECRET, null, null);
    }

    public function test_request_logs_are_scoped_to_the_account_and_mode(): void
    {
        $this->signIn(UserRole::Viewer);
        $row = fn (string $id, ?string $account, bool $live) => RequestLog::create([
            'id' => $id, 'account_id' => $account, 'livemode' => $live, 'method' => 'GET', 'path' => "/v1/{$id}",
            'status' => 200, 'duration_ms' => 12,
        ]);
        $mine = $row('req_mine', $this->billingAccount()->id, false);
        $live = $row('req_live', $this->billingAccount()->id, true);
        $foreign = $row('req_foreign', $this->createAccount('Rival')->id, false);
        $anonymous = $row('req_anon', null, false);

        Livewire::test(ManageRequestLogs::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$live, $foreign, $anonymous]);
    }
}
