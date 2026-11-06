<?php

namespace BillingPlatform\Sdk\Exception;

/** Idempotency key reused with other parameters, invalid, or still in flight. */
class IdempotencyException extends ApiErrorException {}
