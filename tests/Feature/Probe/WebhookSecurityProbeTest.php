<?php

namespace Tests\Feature\Probe;

use App\Billing\Support\DnsResolver;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookSecurityProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    public function test_idempotency_cache_does_not_store_the_webhook_secret_in_plaintext(): void
    {
        $secret = $this->postJson('/v1/webhook_endpoints', ['url' => 'https://hooks.example.com/a', 'enabled_events' => ['*']],
            $this->apiHeaders() + ['Idempotency-Key' => 'we-create'])->assertOk()->json('secret');

        $this->assertStringStartsWith('whsec_', $secret);
        $this->assertStringNotContainsString($secret, (string) DB::table('idempotency_keys')->where('key', 'we-create')->value('response_body'));
    }

    public function test_partial_test_gateway_config_never_falls_back_to_live_credentials_in_production(): void
    {
        config([
            'billing.payments.providers.external.endpoint' => 'https://live-gateway.test',
            'billing.payments.providers.external.token' => 'live_tok',
            'billing.payments.providers.external.webhook_secret' => 'live_secret',
            'billing.payments.providers.external.test' => ['webhook_secret' => 'test_secret'],
        ]);
        app()->instance('env', 'production');
        Http::fake(['*' => Http::response(['reference' => 'ref_1', 'redirect_url' => 'https://pay.test/x', 'status' => 'requires_action'])]);

        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'provider' => 'external'], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');

        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'https://live-gateway.test'));
    }
}
