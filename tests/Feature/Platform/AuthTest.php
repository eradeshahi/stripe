<?php

namespace Tests\Feature\Platform;

use App\Models\ApiKey;
use App\Models\RequestLog;
use Tests\TestCase;

class AuthTest extends TestCase
{
    public function test_missing_key_is_rejected_in_stripe_error_shape(): void
    {
        $this->getJson('/v1/customers')
            ->assertStatus(401)
            ->assertJsonPath('error.type', 'invalid_request_error')
            ->assertJsonPath('error.code', 'api_key_missing')
            ->assertHeader('Request-Id');
    }

    public function test_invalid_revoked_and_wrong_format_keys_are_rejected(): void
    {
        $this->getJson('/v1/customers', ['Authorization' => 'Bearer nope'])->assertStatus(401)->assertJsonPath('error.code', 'api_key_invalid');

        $unknown = 'sk_test_'.str_repeat('a', 48);
        $this->getJson('/v1/customers', ['Authorization' => "Bearer {$unknown}"])->assertStatus(401);

        $key = ApiKey::issue($this->billingAccount(), false);
        $key->update(['revoked_at' => now()]);
        $this->getJson('/v1/customers', ['Authorization' => 'Bearer '.$key->plaintext])
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'api_key_expired');
    }

    public function test_keys_are_stored_hashed_and_shown_once(): void
    {
        $key = ApiKey::issue($this->billingAccount(), true);

        $this->assertStringStartsWith('sk_live_', $key->plaintext);
        $this->assertNotSame($key->plaintext, $key->fresh()->hash);
        $this->assertSame(hash('sha256', $key->plaintext), $key->fresh()->hash);
        $this->assertNull(ApiKey::find($key->id)->plaintext);
    }

    public function test_restricted_key_is_limited_to_its_scopes(): void
    {
        $readOnly = $this->restrictedHeaders(['customers' => 'read']);

        $this->getJson('/v1/customers', $readOnly)->assertOk();
        $this->postJson('/v1/customers', ['name' => 'X'], $readOnly)
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'api_key_permission_denied');

        $other = $this->restrictedHeaders(['invoices' => 'write']);
        $this->getJson('/v1/customers', $other)->assertStatus(403);

        $writer = $this->restrictedHeaders(['customers' => 'write']);
        $this->postJson('/v1/customers', ['name' => 'X'], $writer)->assertOk();
        $this->getJson('/v1/customers', $writer)->assertOk();
    }

    public function test_requests_are_logged_after_the_response(): void
    {
        $response = $this->getJson('/v1/customers', $this->apiHeaders());

        $log = RequestLog::find($response->headers->get('Request-Id'));

        $this->assertNotNull($log);
        $this->assertSame($this->billingAccount()->id, $log->account_id);
        $this->assertSame(['GET', '/v1/customers', 200], [$log->method, $log->path, $log->status]);
        $this->assertFalse($log->livemode);
    }

    public function test_rate_limit_is_enforced_per_key(): void
    {
        config(['billing.rate_limit.test_per_second' => 2]);
        $headers = $this->apiHeaders();

        $this->getJson('/v1/customers', $headers)->assertOk();
        $this->getJson('/v1/customers', $headers)->assertOk();
        $this->getJson('/v1/customers', $headers)->assertStatus(429)->assertJsonPath('error.code', 'rate_limit')->assertHeader('Retry-After');
    }

    public function test_validation_and_unknown_routes_use_the_error_envelope(): void
    {
        $headers = $this->apiHeaders();

        $this->postJson('/v1/customers', ['email' => 'not-an-email'], $headers)
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'parameter_invalid')
            ->assertJsonPath('error.param', 'email');

        $this->getJson('/v1/nothing_here', $headers)->assertStatus(404)->assertJsonPath('error.type', 'invalid_request_error');
    }
}
