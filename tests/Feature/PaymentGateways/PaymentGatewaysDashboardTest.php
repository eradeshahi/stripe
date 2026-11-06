<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\UserRole;
use App\Filament\Resources\PaymentGateways\Pages\ManagePaymentGateways;
use App\Models\AuditLog;
use App\Models\PaymentGateway;
use App\Models\User;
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

    private function signIn(UserRole $role): void
    {
        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'tester-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]));
        $this->travel(16)->minutes();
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
}
