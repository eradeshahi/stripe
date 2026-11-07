<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Payments\RefundRecorder;
use App\Billing\Payments\RefundStatus;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\Payments\Pages\ViewPayment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentScreensTest extends TestCase
{
    private function actAs(UserRole $role): void
    {
        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]));
    }

    private function succeededPayment(): Payment
    {
        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();

        return Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'fake',
            'provider_reference' => 'prov_1', 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
        ]);
    }

    public function test_admin_views_a_payment_and_records_a_refund_reference(): void
    {
        $payment = $this->succeededPayment();
        $this->actAs(UserRole::Admin);

        $this->get('/dashboard/payments')->assertOk()->assertSee($payment->id);
        $this->get("/dashboard/payments/{$payment->id}")->assertOk()->assertSee('prov_1');
        Livewire::test(ListPayments::class)->assertCanSeeTableRecords([$payment]);

        Livewire::test(ViewPayment::class, ['record' => $payment->id])
            ->callAction('recordRefund', ['reference' => 're_ext_1', 'amount' => '4.00', 'status' => 'succeeded'])
            ->assertHasNoActionErrors();

        $this->assertSame(400, $payment->fresh()->refunded_amount);
        $this->assertDatabaseHas('refunds', ['reference' => 're_ext_1', 'amount' => 400]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.refund_recorded']);
    }

    public function test_refunding_more_than_the_payment_is_refused(): void
    {
        $payment = $this->succeededPayment();
        $this->actAs(UserRole::Admin);

        Livewire::test(ViewPayment::class, ['record' => $payment->id])
            ->callAction('recordRefund', ['reference' => 're_big', 'amount' => '50.00', 'status' => 'succeeded'])
            ->assertNotified();

        $this->assertSame(0, $payment->fresh()->refunded_amount);
    }

    public function test_viewer_cannot_record_refunds(): void
    {
        $payment = $this->succeededPayment();
        $this->actAs(UserRole::Viewer);

        Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertActionHidden('recordRefund');
        $this->get("/dashboard/payments/{$payment->id}")->assertOk();
    }

    public function test_admin_reverses_a_bounced_refund_with_a_fresh_password_unless_the_gateway_issued_it_and_reports_refunds(): void
    {
        $payment = $this->succeededPayment();
        $refund = app(RefundRecorder::class)->record($payment, ['reference' => 're_bounced', 'amount' => 400]);
        $this->actAs(UserRole::Admin);
        $this->travel(16)->minutes();
        $form = ['refund' => $refund->id, 'status' => 'failed'];

        Livewire::test(ViewPayment::class, ['record' => $payment->id])->mountAction('reverseRefund')
            ->fillForm($form + ['confirm_password' => 'wrong'])->callMountedAction()->assertHasFormErrors(['confirm_password']);
        $this->assertSame(RefundStatus::Succeeded, $refund->fresh()->status);

        Livewire::test(ViewPayment::class, ['record' => $payment->id])->mountAction('reverseRefund')
            ->fillForm($form + ['confirm_password' => 'secret-pass'])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame([RefundStatus::Failed, 0], [$refund->fresh()->status, $payment->fresh()->refunded_amount]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.refund_reversed']);

        $gateway = PaymentGateway::create(['driver' => 'stripe', 'name' => 'Stripe', 'active' => true, 'credentials' => ['secret_key' => 'sk_test_51SecretKeyValue9876', 'webhook_secret' => 'whsec_test']]);
        $stripe = Payment::create([
            'invoice_id' => $payment->invoice_id, 'customer_id' => $payment->customer_id, 'provider' => 'stripe', 'payment_gateway_id' => $gateway->id,
            'provider_reference' => 'cs_1', 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
        ]);
        $issued = app(RefundRecorder::class)->record($stripe, ['reference' => 're_stripe', 'amount' => 100, 'status' => 'pending', 'issued_via' => 'gateway']);
        app(RefundRecorder::class)->record($stripe, ['reference' => 're_stripe_2', 'amount' => 100, 'issued_via' => 'mirrored']);
        Livewire::test(ViewPayment::class, ['record' => $stripe->id])->assertActionHidden('reverseRefund')->assertActionHidden('settleRefund')->assertActionVisible('recordRefund');
        $this->get("/dashboard/payments/{$stripe->id}")->assertOk()->assertSee('Issued at the gateway')->assertSee('Made at the gateway');

        // One the merchant recorded on that connection is the merchant's to change; the gateway's stay off the list.
        $own = app(RefundRecorder::class)->record($stripe, ['reference' => 'bank_re_own', 'amount' => 200]);
        Livewire::test(ViewPayment::class, ['record' => $stripe->id])->assertActionHidden('settleRefund')->mountAction('reverseRefund')
            ->assertFormFieldExists('refund', fn ($field) => array_keys($field->getOptions()) === [$own->id])
            ->fillForm(['refund' => $own->id, 'status' => 'canceled', 'confirm_password' => 'secret-pass'])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame([RefundStatus::Canceled, RefundStatus::Pending, 100], [$own->fresh()->status, $issued->fresh()->status, $stripe->fresh()->refunded_amount]);
    }
}
