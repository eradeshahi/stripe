<?php

namespace BillingPlatform\Sdk\Exception;

/** Bad parameters or a state conflict (400, 409, and unknown ids). */
class InvalidRequestException extends ApiErrorException {}
