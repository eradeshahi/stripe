<?php

namespace BillingPlatform\Sdk\Exception;

class RateLimitException extends ApiErrorException
{
    /** Seconds from the Retry-After header, when the API sent one. */
    public function getRetryAfter(): ?int
    {
        $value = $this->getHttpHeaders()['retry-after'] ?? null;

        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }
}
