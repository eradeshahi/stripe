<?php

namespace Tests\Feature\Platform;

use Tests\TestCase;

class MalformedInputTest extends TestCase
{
    public function test_nul_bytes_are_rejected_in_json_bodies_and_queries(): void
    {
        $this->postJson('/v1/customers', ['name' => "Ann\0Lee"], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.type', 'invalid_request_error');

        $this->postJson('/v1/customers', ['metadata' => ["k\0" => 'v']], $this->apiHeaders())->assertStatus(400);
        $this->getJson('/v1/customers?email=a%00b', $this->apiHeaders())->assertStatus(400);
        $this->postJson('/v1/customers', ['name' => 'Ann Lee'], $this->apiHeaders())->assertOk();
    }
}
