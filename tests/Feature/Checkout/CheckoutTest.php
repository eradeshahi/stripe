<?php

namespace Tests\Feature\Checkout;

use App\Models\CheckoutSession;
use App\Models\Event;
use App\Models\Price;
use App\Models\Subscription;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
    }

    private function makeSession(array $params = [], ?Price $price = null, ?array $headers = null)
    {
        $price ??= $this->makePrice();

        return $this->postJson('/v1/checkout/sessions', $params + [
            'mode' => 'subscription',
            'line_items' => [['price' => $price->id, 'quantity' => 1]],
            'success_url' => 'https://shop.example.com/done?s={CHECKOUT_SESSION_ID}',
            'cancel_url' => 'https://shop.example.com/cart',
        ], $headers ?? $this->apiHeaders());
    }

    private function token(string $url): string
    {
        return basename(parse_url($url, PHP_URL_PATH));
    }

    private function eventTypes(): array
    {
        return Event::query()->oldest('id')->pluck('type')->all();
    }

    public function test_session_api_create_retrieve_list_and_expire(): void
    {
        $created = $this->makeSession(['client_reference_id' => 'order_9', 'metadata' => ['k' => 'v']])->assertOk()
            ->assertJsonPath('object', 'checkout.session')
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('payment_status', 'unpaid')
            ->assertJsonPath('amount_total', 1000)
            ->assertJsonPath('client_reference_id', 'order_9')
            ->json();

        $this->assertStringContainsString('/c/pay/', $created['url']);
        $this->getJson("/v1/checkout/sessions/{$created['id']}?expand[]=line_items", $this->apiHeaders())
            ->assertOk()->assertJsonPath('line_items.data.0.quantity', 1)->assertJsonPath('url', $created['url']);
        $this->getJson("/v1/checkout/sessions/{$created['id']}/line_items", $this->apiHeaders())->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/v1/checkout/sessions/{$created['id']}/line_items?expand[]=data.price", $this->apiHeaders())->assertOk()->assertJsonPath('data.0.price.object', 'price');
        $this->getJson('/v1/checkout/sessions?status=open', $this->apiHeaders())->assertOk()->assertJsonCount(1, 'data');

        $this->postJson("/v1/checkout/sessions/{$created['id']}/expire", [], $this->apiHeaders())
            ->assertOk()->assertJsonPath('status', 'expired')->assertJsonPath('url', null);
        $this->postJson("/v1/checkout/sessions/{$created['id']}/expire", [], $this->apiHeaders())->assertStatus(400);
        $this->assertSame(['checkout.session.expired'], $this->eventTypes());
        $this->get($created['url'])->assertStatus(410);
    }

    public function test_trial_session_completes_without_payment(): void
    {
        $created = $this->makeSession(['subscription_data' => ['trial_period_days' => 7]])->assertOk()->assertJsonPath('amount_total', 0)->json();
        $token = $this->token($created['url']);

        $this->get("/c/pay/{$token}")->assertOk()->assertSee('7-day trial');

        $this->post("/c/pay/{$token}", ['email' => 'buyer@example.com', 'name' => 'Buyer'])
            ->assertRedirect("https://shop.example.com/done?s={$created['id']}");

        $session = CheckoutSession::query()->findOrFail($created['id']);
        $this->assertSame('complete', $session->status);
        $this->assertSame('paid', $session->payment_status);
        $this->assertSame('trialing', Subscription::query()->findOrFail($session->subscription_id)->status->value);
        $this->assertSame('buyer@example.com', $session->customer_details['email']);
        $this->assertSame(
            ['customer.created', 'customer.subscription.created'],
            array_values(array_intersect($this->eventTypes(), ['customer.created', 'customer.subscription.created'])),
        );
        $this->assertSame('checkout.session.completed', last($this->eventTypes()));

        // The link keeps working after completion: it only forwards to success_url.
        $this->get("/c/pay/{$token}")->assertRedirect("https://shop.example.com/done?s={$created['id']}");
    }

    public function test_priced_session_starts_provider_payment_and_flips_to_paid_when_invoice_is_paid(): void
    {
        $created = $this->makeSession(['allow_promotion_codes' => true])->assertOk()->json();
        $token = $this->token($created['url']);

        $response = $this->post("/c/pay/{$token}", ['email' => 'buyer@example.com']);
        $this->assertStringStartsWith('https://payments.test/checkout/', $response->headers->get('Location'));

        $session = CheckoutSession::query()->findOrFail($created['id']);
        $this->assertSame(['complete', 'unpaid'], [$session->status, $session->payment_status]);
        $subscription = Subscription::query()->findOrFail($session->subscription_id);
        $this->assertSame('incomplete', $subscription->status->value);
        $this->get("/c/pay/{$token}")->assertOk()->assertSee('Waiting for your payment');

        $this->postJson("/v1/invoices/{$session->invoice_id}/pay", ['payment_reference' => 'ref_1'], $this->apiHeaders())->assertOk();

        $this->assertSame('paid', $session->fresh()->payment_status);
        $this->assertSame('active', $subscription->fresh()->status->value);
        $this->assertContains('checkout.session.async_payment_succeeded', $this->eventTypes());
        $this->get("/c/pay/{$token}")->assertRedirect("https://shop.example.com/done?s={$created['id']}");
    }

    public function test_promotion_code_is_applied_on_completion(): void
    {
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 50, 'duration' => 'once'], $this->apiHeaders())->json('id');
        $this->postJson('/v1/promotion_codes', ['promotion' => ['type' => 'coupon', 'coupon' => $coupon], 'code' => 'HALF'], $this->apiHeaders())->assertOk();

        $created = $this->makeSession(['allow_promotion_codes' => true])->json();
        $token = $this->token($created['url']);

        $this->post("/c/pay/{$token}", ['email' => 'a@example.com', 'promotion_code' => 'nope'])->assertSessionHas('error');
        $this->assertSame('open', CheckoutSession::query()->findOrFail($created['id'])->status);

        $this->post("/c/pay/{$token}", ['email' => 'a@example.com', 'promotion_code' => 'half']);
        $this->assertSame(500, CheckoutSession::query()->findOrFail($created['id'])->amount_total);
    }

    public function test_lapsed_session_cannot_complete_and_is_expired_once(): void
    {
        $created = $this->makeSession()->json();
        $token = $this->token($created['url']);

        $this->travel(25)->hours();

        $this->post("/c/pay/{$token}", ['email' => 'late@example.com'])->assertStatus(410);
        $this->assertSame('expired', CheckoutSession::query()->findOrFail($created['id'])->status);
        $this->assertSame(0, Subscription::query()->count());

        $this->artisan('billing:checkout:expire')->assertSuccessful();
        $this->assertSame(1, collect($this->eventTypes())->filter(fn ($t) => $t === 'checkout.session.expired')->count());
    }

    public function test_create_validation_and_tenant_guards(): void
    {
        $oneTime = $this->makePrice(['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null]);
        $this->makeSession([], $oneTime)->assertStatus(400)->assertJsonPath('error.param', 'line_items');
        $this->makeSession(['mode' => 'invoice'])->assertStatus(400)->assertJsonPath('error.param', 'mode');
        $this->makeSession(['mode' => 'setup'])->assertStatus(400)->assertJsonPath('error.param', 'line_items');
        $this->makeSession(['success_url' => 'javascript:alert(1)'])->assertStatus(400)->assertJsonPath('error.param', 'success_url');
        $this->makeSession(['subscription_data' => ['trial_end' => now()->addHours(10)->getTimestamp()]])->assertStatus(400);
        $this->makeSession(['expires_at' => now()->addMinutes(5)->getTimestamp()])->assertStatus(400)->assertJsonPath('error.param', 'expires_at');

        $this->makeSession(['success_url' => 'http://shop.example.com/done'], null, $this->apiHeaders(true))->assertStatus(400);

        $this->billingAccount()->update(['settings' => ['allowed_redirect_hosts' => ['shop.example.com']]]);
        $this->makeSession(['success_url' => 'https://evil.example.net/done'])->assertStatus(400)->assertJsonPath('error.param', 'success_url');
        $this->makeSession()->assertOk();

        $other = $this->createAccount('Other');
        $foreign = $this->inMode(false, fn () => $this->makeCustomer(), $other);
        $this->makeSession(['customer' => $foreign->id])->assertStatus(400)->assertJsonPath('error.code', 'resource_missing')->assertJsonPath('error.param', 'customer');

        $this->get('/c/pay/'.str_repeat('x', 48))->assertNotFound();
    }
}
