<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\UserRole;
use App\Billing\Payments\Gateways\Drivers\StripeDriver;
use App\Billing\Services\AuditLogger;
use App\Filament\Resources\PaymentGateways\Pages\ManagePaymentGateways;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\PaymentGateway;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\Gateways\AcmeDriver;
use Tests\TestCase;

class PaymentGatewaysDashboardTest extends TestCase
{
    private const SECRET = 'acme_dashboard_secret_5555';

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.drivers' => ['acme' => AcmeDriver::class]]);
    }

    private function signIn(UserRole $role): User
    {
        $this->actingAs($user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'tester-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]));
        $this->travel(16)->minutes();

        return $user;
    }

    public function test_an_admin_connects_a_gateway_and_rotates_its_credentials_with_a_fresh_password(): void
    {
        $this->signIn(UserRole::Admin);
        $form = ['driver' => 'acme', 'name' => 'Acme', 'active' => true, 'credentials' => ['acme' => ['merchant_id' => 'm_7', 'api_key' => self::SECRET]]];

        Livewire::test(ManagePaymentGateways::class)->mountAction('connect')->fillForm($form + ['confirm_password' => 'wrong'])
            ->callMountedAction()->assertHasFormErrors(['confirm_password']);
        $this->assertSame(0, PaymentGateway::query()->count());

        Livewire::test(ManagePaymentGateways::class)->mountAction('connect')->fillForm($form + ['confirm_password' => 'tester-password-1'])
            ->callMountedAction()->assertHasNoFormErrors();

        $gateway = PaymentGateway::query()->sole();
        $this->assertSame(self::SECRET, $gateway->connection()->credential('api_key'));

        Livewire::test(ManagePaymentGateways::class)->assertCanSeeTableRecords([$gateway])->assertSee($gateway->webhookUrl())
            ->callTableAction('credentials', $gateway, ['credentials' => ['api_key' => 'acme_rotated_secret_6666', 'merchant_id' => '']])
            ->assertHasNoTableActionErrors();

        $this->assertSame('acme_rotated_secret_6666', $gateway->fresh()->connection()->credential('api_key'));
        $this->assertSame('m_7', $gateway->fresh()->connection()->credential('merchant_id'));
        $this->assertTrue(AuditLog::query()->where('action', 'payment_gateway.credentials_updated')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'payment_gateway.connected')->exists());
        $audit = AuditLog::query()->get()->toJson();
        $this->assertStringNotContainsString(self::SECRET, $audit);
        $this->assertStringNotContainsString('acme_rotated_secret_6666', $audit);
    }

    public function test_developers_and_viewers_cannot_manage_gateways(): void
    {
        PaymentGateway::create(['driver' => 'acme', 'name' => 'Acme', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k']]);
        $this->signIn(UserRole::Developer);

        Livewire::test(ManagePaymentGateways::class)->assertActionHidden('connect')
            ->assertTableActionHidden('edit', PaymentGateway::query()->sole())
            ->assertTableActionHidden('credentials', PaymentGateway::query()->sole());
    }

    public function test_an_optional_credential_is_removed_behind_the_password_and_audited(): void
    {
        $gateway = PaymentGateway::create(['driver' => 'acme', 'name' => 'Acme', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k', 'webhook_secret' => 'whsec_x']]);
        $this->signIn(UserRole::Admin);
        $this->travel(1)->hours();

        Livewire::test(ManagePaymentGateways::class)
            ->callTableAction('credentials', $gateway, ['remove_credentials' => ['webhook_secret'], 'confirm_password' => 'wrong'])->assertHasTableActionErrors(['confirm_password']);
        $this->assertArrayHasKey('webhook_secret', $gateway->fresh()->credentials);

        Livewire::test(ManagePaymentGateways::class)
            ->callTableAction('credentials', $gateway, ['remove_credentials' => ['webhook_secret'], 'confirm_password' => 'tester-password-1'])->assertHasNoTableActionErrors();
        $this->assertSame(['api_key' => 'k', 'merchant_id' => 'm'], $gateway->fresh()->credentials);
        $this->assertSame(['webhook_secret'], AuditLog::query()->where('action', 'payment_gateway.credentials_updated')->sole()->after['removed']);

        Livewire::test(ManagePaymentGateways::class)
            ->callTableAction('credentials', $gateway, ['remove_credentials' => ['api_key']])->assertNotified();
        $this->assertSame('k', $gateway->fresh()->credentials['api_key']);
    }

    public function test_a_credentials_update_writes_one_audit_row(): void
    {
        $gateway = PaymentGateway::create(['driver' => 'acme', 'name' => 'Acme', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k']]);
        // As the dashboard middleware does: model writes of this request are audited automatically.
        app(AuditLogger::class)->begin($this->signIn(UserRole::Admin), '203.0.113.9');
        AuditLog::query()->delete();

        Livewire::test(ManagePaymentGateways::class)
            ->callTableAction('credentials', $gateway, ['credentials' => ['api_key' => 'acme_rotated_7777'], 'confirm_password' => 'tester-password-1'])->assertHasNoTableActionErrors();

        $this->assertSame('acme_rotated_7777', $gateway->fresh()->connection()->credential('api_key'));
        $this->assertSame(['payment_gateway.credentials_updated'], AuditLog::query()->pluck('action')->all());
        $this->assertSame(1, Event::query()->where('type', 'payment_gateway.updated')->where('object_id', $gateway->id)->count());
    }

    public function test_the_dashboard_default_switch_notifies_and_audits_the_connection_that_lost_it(): void
    {
        $old = PaymentGateway::create(['driver' => 'acme', 'name' => 'Old', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k'], 'is_default' => true]);
        $new = PaymentGateway::create(['driver' => 'acme', 'name' => 'New', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k']]);
        $this->signIn(UserRole::Admin);

        Livewire::test(ManagePaymentGateways::class)
            ->callTableAction('edit', $new, ['name' => 'New', 'active' => true, 'is_default' => true, 'currencies' => []])->assertHasNoTableActionErrors();

        $this->assertFalse($old->fresh()->is_default);
        $this->assertSame(['is_default' => true], Event::query()->where('type', 'payment_gateway.updated')->where('object_id', $old->id)->sole()->previous_attributes);
        $this->assertSame(2, AuditLog::query()->where('action', 'payment_gateway.updated')->count());
    }

    public function test_a_connection_whose_driver_was_uninstalled_is_listed_without_actions_that_need_it(): void
    {
        $gateway = PaymentGateway::create(['driver' => 'gone', 'name' => 'Gone', 'credentials' => ['k' => 'v']]);
        $this->signIn(UserRole::Admin);

        Livewire::test(ManagePaymentGateways::class)->assertSuccessful()->assertCanSeeTableRecords([$gateway])->assertSee('Driver not installed')
            ->assertTableActionHidden('edit', $gateway)->assertTableActionHidden('credentials', $gateway)->assertTableActionVisible('delete', $gateway)
            ->callTableAction('delete', $gateway);
        $this->assertSame(0, PaymentGateway::query()->count());
    }

    public function test_connecting_stripe_reports_the_webhook_registration_and_the_admin_can_register_it_again(): void
    {
        config(['billing.payments.drivers.stripe' => StripeDriver::class]);
        $this->signIn(UserRole::Admin);
        $form = ['driver' => 'stripe', 'name' => 'Stripe', 'active' => true, 'credentials' => ['stripe' => ['secret_key' => 'sk_test_51DashboardKey0001']], 'confirm_password' => 'tester-password-1'];

        Livewire::test(ManagePaymentGateways::class)->mountAction('connect')->fillForm($form)->callMountedAction()
            ->assertHasNoFormErrors()->assertNotified(__('The webhook could not be registered automatically'));
        $gateway = PaymentGateway::query()->sole();
        $this->assertSame('failed', $gateway->webhook_registration['status']);

        config(['app.url' => 'https://billing.example.com']);
        Http::fake(['https://api.stripe.com/v1/webhook_endpoints*' => fn (HttpRequest $r) => $r->method() === 'GET'
            ? Http::response(['data' => []])
            : Http::response(['id' => 'we_1', 'secret' => 'whsec_dashboard_1', 'livemode' => false])]);

        Livewire::test(ManagePaymentGateways::class)->callTableAction('register_webhook', $gateway)
            ->assertHasNoTableActionErrors()->assertNotified(__('Webhook registered at the gateway'))->assertSee(__('Registered automatically'));
        $this->assertSame('whsec_dashboard_1', $gateway->fresh()->connection()->credential('webhook_secret'));
    }
}
