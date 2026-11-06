<?php

namespace Tests\Feature\PaymentLinks;

use App\Billing\Services\PaymentLinkService;
use App\Models\CheckoutSession;
use App\Models\Discount;
use App\Models\PaymentLink;
use App\Models\Price;
use App\Models\Subscription;
use Tests\TestCase;

class PaymentLinkCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
    }

    /** @param  array<string, mixed>  $params */
    private function makeLink(array $params = [], ?Price $price = null): PaymentLink
    {
        return app(PaymentLinkService::class)->create($params + ['line_items' => [['price' => ($price ?? $this->makePrice())->id]]]);
    }

    private function token(string $location): string
    {
        return basename(parse_url($location, PHP_URL_PATH));
    }

    public function test_visit_creates_a_session_and_completion_starts_a_trial_with_the_promotion_code(): void
    {
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 50, 'duration' => 'forever'], $this->apiHeaders())->json('id');
        $promotion = $this->postJson('/v1/promotion_codes', ['promotion' => ['type' => 'coupon', 'coupon' => $coupon], 'code' => 'HALF'], $this->apiHeaders())->json('id');

        $link = $this->makeLink([
            'allow_promotion_codes' => true,
            'subscription_data' => ['trial_period_days' => 7, 'metadata' => ['plan' => 'pro']],
            'metadata' => ['campaign' => 'spring'],
        ]);

        $response = $this->get($link->url())->assertRedirect()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertCookieMissing(config('session.cookie'));
        $token = $this->token($response->headers->get('Location'));
        $this->assertStringContainsString('/c/pay/', $response->headers->get('Location'));

        $session = CheckoutSession::query()->sole();
        $this->assertSame([$link->id, 'open', 0, ['campaign' => 'spring'], true], [$session->payment_link_id, $session->status, $session->amount_total, $session->metadata, $session->allow_promotion_codes]);
        $this->getJson("/v1/checkout/sessions/{$session->id}", $this->apiHeaders())->assertJsonPath('payment_link', $link->id);

        $this->get("/c/pay/{$token}")->assertOk()->assertSee('7-day trial')->assertSee('Promotion code');
        $this->post("/c/pay/{$token}", ['email' => 'buyer@example.com', 'promotion_code' => 'half'])
            ->assertRedirect($link->url().'/confirmation');

        $subscription = Subscription::query()->sole();
        $this->assertSame(['trialing', ['plan' => 'pro']], [$subscription->status->value, $subscription->metadata]);
        $this->assertNotNull($subscription->trial_end);
        $this->assertSame($promotion, Discount::query()->where('subscription_id', $subscription->id)->sole()->promotion_code_id);
        $this->assertSame('complete', $session->fresh()->status);
        $this->assertSame($link->id, $session->fresh()->payment_link_id);

        $this->get($link->url().'/confirmation')->assertOk()->assertSee('Thank you');

        // Every visit is a new session.
        $this->get($link->url())->assertRedirect();
        $this->assertSame(2, CheckoutSession::query()->count());
    }

    public function test_redirect_after_completion_prefill_and_confirmation_message(): void
    {
        $link = $this->makeLink([
            'subscription_data' => ['trial_period_days' => 3],
            'after_completion' => ['type' => 'redirect', 'redirect' => ['url' => 'https://shop.example.com/thanks?s={CHECKOUT_SESSION_ID}']],
        ]);

        $location = $this->get($link->url().'?prefilled_email=buyer@example.com&client_reference_id=cust_9')->assertRedirect()->headers->get('Location');
        $session = CheckoutSession::query()->sole();
        $this->assertSame(['buyer@example.com', 'cust_9'], [$session->customer_email, $session->client_reference]);

        $this->post('/c/pay/'.$this->token($location), [])->assertRedirect("https://shop.example.com/thanks?s={$session->id}");

        $this->get($link->url().'?prefilled_email=not-an-email&client_reference_id='.urlencode('a b'))->assertRedirect();
        $ignored = CheckoutSession::query()->latest('id')->first();
        $this->assertSame([null, null], [$ignored->customer_email, $ignored->client_reference]);

        $this->billingAccount()->update(['settings' => ['allowed_redirect_hosts' => ['shop.example.com']]]);
        $confirmation = $this->makeLink(['after_completion' => ['type' => 'hosted_confirmation', 'hosted_confirmation' => ['custom_message' => 'Welcome aboard']]]);
        $this->get($confirmation->url())->assertRedirect();
        $this->get($confirmation->url().'/confirmation')->assertOk()->assertSee('Welcome aboard');
    }

    public function test_inactive_link_and_archived_price_show_the_unavailable_page(): void
    {
        $price = $this->makePrice();
        $link = $this->makeLink(price: $price);
        app(PaymentLinkService::class)->update($link, ['active' => false]);

        $this->get($link->url())->assertStatus(410)->assertSee('no longer available')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
        $this->assertSame(0, CheckoutSession::query()->count());

        app(PaymentLinkService::class)->update($link, ['active' => true]);
        $this->get($link->url())->assertRedirect();

        $price->update(['active' => false]);
        $this->get($link->url())->assertStatus(410)->assertSee('no longer available');
        $this->assertSame(1, CheckoutSession::query()->count());
    }

    public function test_adjustable_quantity_is_enforced_on_the_hosted_page(): void
    {
        $link = $this->makeLink([
            'line_items' => [['price' => $this->makePrice()->id, 'quantity' => 2, 'adjustable_quantity' => ['enabled' => true, 'minimum' => 1, 'maximum' => 5]]],
            'subscription_data' => ['trial_period_days' => 7],
        ]);

        $token = $this->token($this->get($link->url())->assertRedirect()->headers->get('Location'));
        $item = CheckoutSession::query()->sole()->items()->sole();
        $this->assertEquals(['enabled' => true, 'minimum' => 1, 'maximum' => 5], $item->adjustable_quantity);

        $this->get("/c/pay/{$token}")->assertOk()->assertSee('min="1"', false)->assertSee('max="5"', false);

        foreach ([6, 0] as $quantity) {
            $this->post("/c/pay/{$token}", ['email' => 'a@example.com', 'quantities' => [$item->id => $quantity]])->assertSessionHas('error');
        }
        $this->assertSame(0, Subscription::query()->count());

        $this->post("/c/pay/{$token}", ['email' => 'a@example.com', 'quantities' => [$item->id => 4]])->assertRedirect();
        $this->assertSame(4, Subscription::query()->sole()->items()->sole()->quantity);
    }

    public function test_public_tokens_are_tenant_isolated_and_mode_bound(): void
    {
        config(['app.url' => 'https://billing.example.com']);
        $other = $this->createAccount('Other Co');
        $mine = $this->makeLink();
        $theirs = $this->inMode(false, fn () => $this->makeLink(), $other);
        $live = $this->inMode(true, fn () => $this->makeLink());

        $this->get($mine->url())->assertRedirect();
        $this->get($theirs->url())->assertRedirect();
        $this->get($live->url())->assertRedirect();

        $sessions = CheckoutSession::withoutGlobalScopes()->get()->keyBy('payment_link_id');
        $this->assertSame([$this->billingAccount()->id, false], [$sessions[$mine->id]->account_id, (bool) $sessions[$mine->id]->livemode]);
        $this->assertSame([$other->id, false], [$sessions[$theirs->id]->account_id, (bool) $sessions[$theirs->id]->livemode]);
        $this->assertSame([$this->billingAccount()->id, true], [$sessions[$live->id]->account_id, (bool) $sessions[$live->id]->livemode]);

        $this->getJson('/v1/checkout/sessions', $this->apiHeaders())->assertJsonCount(1, 'data')->assertJsonPath('data.0.payment_link', $mine->id);
        $this->getJson('/v1/checkout/sessions', $this->apiHeaders(false, $other))->assertJsonCount(1, 'data')->assertJsonPath('data.0.payment_link', $theirs->id);
        $this->getJson("/v1/checkout/sessions?payment_link={$mine->id}", $this->apiHeaders())->assertJsonCount(1, 'data');
        $this->getJson("/v1/checkout/sessions?payment_link={$theirs->id}", $this->apiHeaders())->assertJsonCount(0, 'data');

        $this->get('/l/'.str_repeat('a', 32))->assertNotFound();
        $this->get('/l/'.$mine->id)->assertNotFound();
        $this->get('/l/'.substr($mine->public_token, 0, 31))->assertNotFound();
        $this->get('/l/'.strtoupper($mine->public_token))->assertNotFound();
    }

    public function test_head_requests_do_not_open_sessions(): void
    {
        $link = $this->makeLink();

        $this->call('HEAD', $link->url())->assertOk()->assertHeader('X-Frame-Options', 'DENY');
        $this->assertSame(0, CheckoutSession::query()->count());
    }

    public function test_public_route_is_rate_limited(): void
    {
        $link = $this->makeLink(['active' => false]);

        foreach (range(1, 30) as $_) {
            $this->get($link->url())->assertStatus(410);
        }

        $this->get($link->url())->assertStatus(429);
    }
}
