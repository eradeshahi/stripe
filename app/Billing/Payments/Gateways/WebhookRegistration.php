<?php

namespace App\Billing\Payments\Gateways;

use SensitiveParameter;

/** The endpoint a driver registered at the gateway, and the credentials it fills (a signing secret, a webhook id). */
final readonly class WebhookRegistration
{
    /** @param  array<string, string>  $credentials */
    public function __construct(
        public string $id,
        #[SensitiveParameter] public array $credentials,
    ) {}

    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'credentials' => '[hidden]'];
    }
}
