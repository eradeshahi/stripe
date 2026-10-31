<?php

namespace BillingPlatform\Sdk\Exception;

/** The API answered with the error envelope `{"error": {"type", "code", "message", "param"}}`. */
class ApiErrorException extends BillingException
{
    /**
     * @param  array<string, string>  $headers  lower-cased names
     * @param  array<string, mixed>|null  $jsonBody
     */
    public function __construct(
        string $message,
        private readonly int $httpStatus,
        private readonly ?string $errorType = null,
        private readonly ?string $errorCode = null,
        private readonly ?string $param = null,
        private readonly array $headers = [],
        private readonly ?string $httpBody = null,
        private readonly ?array $jsonBody = null,
    ) {
        parent::__construct($message, $httpStatus);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getErrorType(): ?string
    {
        return $this->errorType;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getParam(): ?string
    {
        return $this->param;
    }

    public function getRequestId(): ?string
    {
        return $this->headers['request-id'] ?? null;
    }

    /** @return array<string, string> */
    public function getHttpHeaders(): array
    {
        return $this->headers;
    }

    public function getHttpBody(): ?string
    {
        return $this->httpBody;
    }

    /** @return array<string, mixed>|null */
    public function getJsonBody(): ?array
    {
        return $this->jsonBody;
    }
}
