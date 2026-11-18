<?php

namespace Tests\Feature\PaymentLinks;

use App\Billing\Enums\UserRole;
use App\Billing\Support\BillingContext;
use App\Filament\Resources\PaymentLinks\Pages\ManagePaymentLinks;
use App\Models\PaymentGateway;
use App\Models\PaymentLink;
use App\Models\User;
use Livewire\Livewire;
use Tests\Support\Gateways\AcmeDriver;
use Tests\TestCase;

class PaymentLinkGatewayRecheckTest extends TestCase
{
    /** Live mode: test mode always has the sandbox simulator. */
    private function liveMode(): void
    {
        app(BillingContext::class)->activate($this->billingAccount(), true);
    }

    public function test_removing_the_trial_needs_a_gateway_that_can_collect_as_creation_does(): void
    {
        config(['billing.payments.drivers' => ['acme' => AcmeDriver::class]]);
        $this->liveMode();
        $headers = $this->apiHeaders(true);
        $link = $this->postJson('/v1/payment_links', [
            'line_items' => [['price' => $this->makePrice()->id]], 'subscription_data' => ['trial_period_days' => 7],
        ], $headers)->assertOk()->json();

        $this->postJson("/v1/payment_links/{$link['id']}", ['metadata' => ['a' => 'b']], $headers)->assertOk();
        $this->postJson("/v1/payment_links/{$link['id']}", ['subscription_data' => ['trial_period_days' => '']], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->assertSame(7, PaymentLink::query()->find($link['id'])->subscription_data['trial_period_days']);

        PaymentGateway::create(['driver' => 'acme', 'name' => 'Acme', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k'], 'currencies' => ['irr']]);
        $this->postJson("/v1/payment_links/{$link['id']}", ['subscription_data' => ['trial_period_days' => '']], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');

        PaymentGateway::query()->update(['currencies' => null]);
        $this->postJson("/v1/payment_links/{$link['id']}", ['subscription_data' => ['trial_period_days' => '']], $headers)->assertOk()
            ->assertJsonPath('subscription_data.trial_period_days', null);

        // Reactivating a link that pays at once is checked too; deactivating never is.
        PaymentGateway::query()->delete();
        $this->postJson("/v1/payment_links/{$link['id']}", ['active' => false], $headers)->assertOk();
        $this->postJson("/v1/payment_links/{$link['id']}", ['active' => true], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->assertFalse(PaymentLink::query()->find($link['id'])->active);
    }

    public function test_raising_the_limit_of_an_exhausted_link_reopens_it_only_when_a_gateway_can_collect(): void
    {
        config(['billing.payments.drivers' => ['acme' => AcmeDriver::class]]);
        $this->liveMode();
        $gateway = PaymentGateway::create(['driver' => 'acme', 'name' => 'Acme', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k']]);
        $headers = $this->apiHeaders(true);
        $id = $this->postJson('/v1/payment_links', [
            'line_items' => [['price' => $this->makePrice()->id]], 'restrictions' => ['completed_sessions' => ['limit' => 1]],
        ], $headers)->assertOk()->json('id');
        PaymentLink::query()->whereKey($id)->update(['completed_sessions_count' => 1]);
        $gateway->delete();
        $limit = fn (int|string $n) => ['restrictions' => ['completed_sessions' => ['limit' => $n]]];

        // Still exhausted: nothing reopens, nothing is checked.
        $this->postJson("/v1/payment_links/{$id}", $limit(1) + ['metadata' => ['a' => 'b']], $headers)->assertOk();

        $this->postJson("/v1/payment_links/{$id}", $limit(5), $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->postJson("/v1/payment_links/{$id}", $limit(''), $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->assertSame(1, PaymentLink::query()->find($id)->completed_sessions_limit);

        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => 'admin@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Admin,
        ]));
        Livewire::test(ManagePaymentLinks::class)
            ->callTableAction('change_limit', PaymentLink::query()->find($id), ['limit' => 5])
            ->assertNotified('Action failed');
        $this->assertSame(1, PaymentLink::query()->find($id)->completed_sessions_limit);

        PaymentGateway::create(['driver' => 'acme', 'name' => 'Acme', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k']]);
        Livewire::test(ManagePaymentLinks::class)
            ->callTableAction('change_limit', PaymentLink::query()->find($id), ['limit' => 5])
            ->assertNotified('Payment link updated');
        $this->assertSame(5, PaymentLink::query()->find($id)->completed_sessions_limit);
    }
}
