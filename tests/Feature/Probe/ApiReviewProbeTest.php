<?php

namespace Tests\Feature\Probe;

use App\Billing\Support\RedirectUrlGuard;
use App\Models\CheckoutSession;
use App\Models\RequestLog;
use Tests\TestCase;

/** Defects found by the pre-pilot review of the API surface and public pages, kept as regression tests. */
class ApiReviewProbeTest extends TestCase
{
    public function test_requests_without_a_valid_key_are_capped_per_ip_and_then_no_longer_logged(): void
    {
        config(['billing.rate_limit.unauthenticated_per_minute' => 3]);

        foreach (range(1, 3) as $i) {
            $this->getJson('/v1/customers', ['Authorization' => 'Bearer sk_test_'.str_repeat('x', 24)])->assertUnauthorized();
        }

        $this->getJson('/v1/customers')->assertStatus(429)->assertJsonPath('error.code', 'rate_limit');
        $this->app->terminate();

        $this->assertLessThanOrEqual(3, RequestLog::query()->count());
        $this->getJson('/v1/customers', $this->apiHeaders())->assertStatus(429);
    }

    public function test_expensive_routes_are_capped_per_account_whatever_the_key(): void
    {
        $this->app['router']->get('/v1/_limited', fn () => 'ok')->middleware(['api', 'billing.auth', 'billing.limit:probe,2']);

        $this->getJson('/v1/_limited', $this->apiHeaders())->assertOk();
        $this->getJson('/v1/_limited', $this->restrictedHeaders(['customers' => 'read']))->assertForbidden();
        $this->getJson('/v1/_limited', $this->apiHeaders())->assertOk();
        $this->getJson('/v1/_limited', $this->apiHeaders())->assertStatus(429);
        $this->getJson('/v1/_limited', $this->apiHeaders(account: $this->createAccount('Other')))->assertOk();
    }

    public function test_expanding_a_payment_method_needs_its_read_scope(): void
    {
        $id = $this->postJson('/v1/checkout/sessions', [
            'mode' => 'subscription', 'line_items' => [['price' => $this->makePrice()->id]], 'success_url' => 'https://example.com/ok',
        ], $this->apiHeaders())->assertOk()->json('id');
        $session = CheckoutSession::query()->findOrFail($id);

        $this->getJson("/v1/checkout/sessions/{$session->id}?expand[]=payment_method", $this->restrictedHeaders(['checkout_sessions' => 'read']))
            ->assertForbidden();
        $this->getJson("/v1/checkout/sessions/{$session->id}?expand[]=payment_method", $this->restrictedHeaders(['checkout_sessions' => 'read', 'payment_methods' => 'read']))
            ->assertOk();
    }

    public function test_a_backslash_cannot_smuggle_another_host_past_the_redirect_allow_list(): void
    {
        $account = $this->billingAccount();
        $account->forceFill(['settings' => ['allowed_redirect_hosts' => ['*.shop.example.com']] + ($account->settings ?? [])])->save();

        $this->assertSame('https://a.shop.example.com/x', $this->inMode(false, fn () => app(RedirectUrlGuard::class)->assert('https://a.shop.example.com/x', 'success_url')));
        $this->postJson('/v1/checkout/sessions', [
            'mode' => 'subscription', 'line_items' => [['price' => $this->makePrice()->id]],
            'success_url' => 'https://evil.com\\.shop.example.com/x',
        ], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.param', 'success_url');
    }
}
