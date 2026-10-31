<?php

namespace BillingPlatform\Sdk\Exception;

class SignatureVerificationException extends BillingException
{
    public function __construct(string $message, private readonly ?string $header = null, private readonly ?string $payload = null)
    {
        parent::__construct($message);
    }

    public function getSigHeader(): ?string
    {
        return $this->header;
    }

    public function getPayload(): ?string
    {
        return $this->payload;
    }
}
