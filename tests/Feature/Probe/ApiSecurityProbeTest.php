<?php

namespace Tests\Feature\Probe;

use App\Models\Invoice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApiSecurityProbeTest extends TestCase
{
    public function test_unrouted_v1_requests_still_carry_a_request_id(): void
    {
        $this->getJson('/v1/no_such_resource', $this->apiHeaders())
            ->assertNotFound()
            ->assertHeader('Request-Id');
    }

    public function test_gateway_connection_errors_do_not_expose_the_internal_endpoint(): void
    {
        config(['billing.payments.providers.external.endpoint' => 'https://payments.internal.corp:8443/gw']);
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host: payments.internal.corp for https://payments.internal.corp:8443/gw/payments'));

        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();

        $response = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'provider' => 'external'], $this->apiHeaders())->assertOk();

        $this->assertStringNotContainsString('internal.corp', $response->getContent());
    }
}
