<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class InvoiceWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_webhook_requires_signature(): void
    {
        $response = $this->postJson('/webhooks/payment', []);

        $response->assertForbidden();
    }
}

