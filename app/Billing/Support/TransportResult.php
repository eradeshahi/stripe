<?php

namespace App\Billing\Support;

final readonly class TransportResult
{
    public function __construct(
        public ?int $status,
        public string $body,
        public ?string $error,
        public ?string $resolvedIp,
        public int $durationMs,
        public string $url,
        public ?string $message = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->error === null && $this->status !== null && $this->status >= 200 && $this->status < 300;
    }
}
