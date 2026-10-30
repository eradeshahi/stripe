<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\IdempotencyKey;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    public function test_replaying_a_key_returns_the_same_response_without_side_effects(): void
    {
        $headers = $this->apiHeaders() + ['Idempotency-Key' => 'key-1'];

        $first = $this->postJson('/v1/customers', ['name' => 'Once'], $headers)->assertOk();
        $second = $this->postJson('/v1/customers', ['name' => 'Once'], $headers)->assertOk()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_same_key_with_different_parameters_conflicts(): void
    {
        $headers = $this->apiHeaders() + ['Idempotency-Key' => 'key-2'];

        $this->postJson('/v1/customers', ['name' => 'A'], $headers)->assertOk();
        $this->postJson('/v1/customers', ['name' => 'B'], $headers)
            ->assertStatus(400)
            ->assertJsonPath('error.type', 'idempotency_error');

        $this->assertSame(1, Customer::query()->count());
    }

    public function test_keys_are_scoped_to_account_and_mode(): void
    {
        $this->postJson('/v1/customers', ['name' => 'A'], $this->apiHeaders() + ['Idempotency-Key' => 'shared'])->assertOk();

        $this->postJson('/v1/customers', ['name' => 'B'], $this->apiHeaders(livemode: true) + ['Idempotency-Key' => 'shared'])->assertOk();
        $this->postJson('/v1/customers', ['name' => 'C'], $this->apiHeaders(account: $this->createAccount()) + ['Idempotency-Key' => 'shared'])->assertOk();

        $this->assertSame(3, IdempotencyKey::withoutGlobalScopes()->count());
    }

    public function test_failed_requests_are_not_stored_and_expired_keys_are_pruned(): void
    {
        $headers = $this->apiHeaders() + ['Idempotency-Key' => 'key-3'];

        $this->postJson('/v1/customers', ['email' => 'bad'], $headers)->assertStatus(400);
        $this->assertSame(0, IdempotencyKey::query()->count());
        $this->postJson('/v1/customers', ['name' => 'Fixed'], $headers)->assertOk();

        $this->travel(25)->hours();
        $this->artisan('billing:prune')->assertSuccessful();

        $this->assertSame(0, IdempotencyKey::withoutGlobalScopes()->count());
    }
}
