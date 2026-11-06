<?php

namespace Tests\Feature\Platform;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Payments\CallbackGuard;
use App\Billing\Support\BillingContext;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TenancyAuthFixesTest extends TestCase
{
    public function test_expand_requires_read_access_to_the_expanded_resource(): void
    {
        $subscription = $this->makeSubscription();
        $invoices = $this->restrictedHeaders(['invoices' => 'read']);

        $this->getJson('/v1/invoices?expand[]=data.customer', $invoices)->assertStatus(403);
        $this->getJson("/v1/subscriptions/{$subscription->id}?expand[]=latest_invoice", $this->restrictedHeaders(['subscriptions' => 'read']))->assertStatus(403);

        $this->getJson('/v1/invoices?expand[]=data.customer', $this->restrictedHeaders(['invoices' => 'read', 'customers' => 'read']))
            ->assertOk()->assertJsonPath('data.0.customer.object', 'customer');
        $this->getJson('/v1/invoices', $invoices)->assertOk();
    }

    public function test_test_mode_payments_never_use_live_gateway_credentials(): void
    {
        config([
            'billing.payments.providers.external.endpoint' => 'https://live-gateway.test',
            'billing.payments.providers.external.token' => 'live_tok',
            'billing.payments.providers.external.webhook_secret' => 'live_secret',
        ]);
        app()->instance('env', 'production');
        Http::fake(['*' => Http::response(['reference' => 'ref_1', 'redirect_url' => 'https://pay.test/x', 'status' => 'requires_action'])]);

        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $start = fn () => $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'provider' => 'external'], $this->apiHeaders());

        $start()->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        Http::assertNothingSent();

        config([
            'billing.payments.providers.external.test' => ['endpoint' => 'https://test-gateway.test', 'token' => 'test_tok', 'webhook_secret' => 'test_secret'],
        ]);
        Payment::query()->delete();
        $payment = $start()->assertOk()->json();

        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://test-gateway.test')
            && $request->hasHeader('Authorization', 'Bearer test_tok') && $request['livemode'] === false);

        $raw = json_encode(['callback_id' => 'cb_m', 'payment_id' => $payment['id'], 'status' => 'succeeded']);
        $send = function (string $secret) use ($raw) {
            $ts = now()->getTimestamp();

            return $this->call('POST', '/webhooks/payments/external', [], [], [], $this->transformHeadersToServerVars([
                'X-Timestamp' => (string) $ts, 'X-Signature' => CallbackGuard::sign($raw, $secret, $ts), 'Accept' => 'application/json',
            ]), $raw);
        };

        $send('live_secret')->assertStatus(404);
        $this->assertNotSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $send('test_secret')->assertOk();
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_dashboard_record_page_rechecks_the_active_account_on_every_request(): void
    {
        $user = User::create([
            'name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Viewer,
        ]);
        $this->actingAs($user);
        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();

        $page = Livewire::test(ViewInvoice::class, ['record' => $invoice->id]);
        $page->call('$refresh')->assertOk();

        $other = $this->createAccount('Home B');
        $user->memberships()->attach($other, ['role' => UserRole::Admin->value]);
        app(BillingContext::class)->activate($other, false);

        $page->call('$refresh')->assertStatus(404);
    }

    public function test_custom_product_ids_are_unique_per_tenant_and_do_not_leak(): void
    {
        $this->postJson('/v1/products', ['id' => 'pro', 'name' => 'A pro'], $this->apiHeaders())->assertOk()->assertJsonPath('id', 'pro');
        $this->postJson('/v1/products', ['id' => 'pro', 'name' => 'Again'], $this->apiHeaders())->assertStatus(400);

        $other = $this->apiHeaders(account: $this->createAccount('Rival'));
        $response = $this->postJson('/v1/products', ['id' => 'pro', 'name' => 'B pro'], $other)->assertOk();

        $this->assertNotSame('pro', $response->json('id'));
        $this->assertSame(2, Product::withoutGlobalScopes()->count());
    }
}
