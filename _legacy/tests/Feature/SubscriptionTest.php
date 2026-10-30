<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_subscription_creation_requires_authentication(): void
    {
        $response = $this->postJson('/api/v1/subscriptions', []);

        $response->assertUnauthorized();
    }
}

