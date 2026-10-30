<?php

declare(strict_types=1);

namespace App\Support\DTOs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

final class SubscriptionData
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly array $payload,
    ) {
    }

    public function customerId(): string
    {
        return (string) Arr::get($this->payload, 'customer_id');
    }

    public function planId(): string
    {
        return (string) Arr::get($this->payload, 'plan_id');
    }

    public function status(): string
    {
        return (string) Arr::get($this->payload, 'status', 'pending');
    }

    public function trialEndsAt(): ?CarbonImmutable
    {
        $value = Arr::get($this->payload, 'trial_ends_at');

        return $value ? CarbonImmutable::parse((string) $value) : null;
    }

    public function billingCycleAnchor(): ?CarbonImmutable
    {
        $value = Arr::get($this->payload, 'billing_cycle_anchor');

        return $value ? CarbonImmutable::parse((string) $value) : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function items(): array
    {
        /** @var array<int, array<string, mixed>> $items */
        $items = Arr::get($this->payload, 'items', []);

        return $items;
    }

    public function discountCode(): ?string
    {
        $code = Arr::get($this->payload, 'discount_code');

        return $code !== null ? trim((string) $code) : null;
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

    public function actor(): ?string
    {
        $actor = Arr::get($this->payload, 'actor_id');

        return $actor ? (string) $actor : null;
    }

    public function shouldGenerateInvoiceImmediately(): bool
    {
        return (bool) Arr::get($this->payload, 'generate_invoice', true);
    }

    /**
     * @return array<string, mixed>
     */
    public function initialInvoiceOptions(): array
    {
        /** @var array<string, mixed> $options */
        $options = Arr::get($this->payload, 'invoice_options', []);

        return $options;
    }
}

