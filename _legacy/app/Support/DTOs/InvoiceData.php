<?php

declare(strict_types=1);

namespace App\Support\DTOs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

final class InvoiceData
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly array $payload,
    ) {
    }

    public function subscriptionId(): string
    {
        return (string) Arr::get($this->payload, 'subscription_id');
    }

    public function currency(): string
    {
        return (string) Arr::get($this->payload, 'currency');
    }

    public function dueAt(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) Arr::get($this->payload, 'due_at'));
    }

    public function billingPeriodStart(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) Arr::get($this->payload, 'billing_period_start'));
    }

    public function billingPeriodEnd(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) Arr::get($this->payload, 'billing_period_end'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function lineItems(): array
    {
        /** @var array<int, array<string, mixed>> $items */
        $items = Arr::get($this->payload, 'line_items', []);

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        /** @var array<string, mixed> $metadata */
        $metadata = Arr::get($this->payload, 'metadata', []);

        return $metadata;
    }
}

