<?php

declare(strict_types=1);

namespace App\Support\DTOs;

use Illuminate\Support\Arr;

final class DiscountResponse
{
    public function __construct(
        private readonly bool $valid,
        private readonly ?string $code,
        private readonly ?float $percentage,
        private readonly ?int $amountCents,
        private readonly array $rawPayload = [],
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            valid: (bool) Arr::get($payload, 'valid', false),
            code: Arr::get($payload, 'discount_code'),
            percentage: Arr::has($payload, 'discount_percentage')
                ? (float) Arr::get($payload, 'discount_percentage')
                : null,
            amountCents: Arr::has($payload, 'discount_amount_cents')
                ? (int) Arr::get($payload, 'discount_amount_cents')
                : null,
            rawPayload: $payload,
        );
    }

    public function isValid(): bool
    {
        return $this->valid;
    }

    public function discountCode(): ?string
    {
        return $this->code;
    }

    public function percentage(): ?float
    {
        return $this->percentage;
    }

    public function amountCents(): ?int
    {
        return $this->amountCents;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->rawPayload;
    }
}

