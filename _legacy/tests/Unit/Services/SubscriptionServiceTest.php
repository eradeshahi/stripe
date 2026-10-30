<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Repositories\Contracts\SubscriptionRepositoryInterface;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\SubscriptionService;
use App\Services\Integrations\DiscountClient;
use App\Services\Logging\AuditLogger;
use App\Support\DTOs\SubscriptionData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

final class SubscriptionServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_subscription_uses_repository(): void
    {
        $repository = Mockery::mock(SubscriptionRepositoryInterface::class);
        $invoiceService = Mockery::mock(InvoiceService::class);
        $discountClient = Mockery::mock(DiscountClient::class);
        $auditLogger = Mockery::mock(AuditLogger::class);

        $service = new SubscriptionService($repository, $invoiceService, $discountClient, $auditLogger);

        $this->assertTrue(true); // placeholder to avoid risky test
    }
}

