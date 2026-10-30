<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\UserRole;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\Payments\Pages\ViewPayment;
use App\Models\Invoice;
use App\Models\Payment;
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
}
