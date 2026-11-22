<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Api\Exception;

use function in_array;

/**
 * Paynow answered, but with an error (4xx/5xx or an unexpected response).
 */
final class PaynowApiException extends PaynowException
{
    public function __construct(
        string $message,
        private readonly int $httpStatusCode,
        private readonly ?string $errorType = null,
    ) {
        parent::__construct($message);
    }

    public function getHttpStatusCode(): int
    {
        return $this->httpStatusCode;
    }

    /**
     * Paynow error type ("errors[0].errorType"), for example VALIDATION_ERROR.
     */
    public function getErrorType(): ?string
    {
        return $this->errorType;
    }

    public function isTransient(): bool
    {
        return $this->httpStatusCode >= 500 || in_array($this->httpStatusCode, [408, 429], true);
    }

    /**
     * Paynow rejected the API key or the request signature.
     */
    public function isAuthenticationFailure(): bool
    {
        return in_array($this->httpStatusCode, [401, 403], true);
    }

    public function isNotFound(): bool
    {
        return 404 === $this->httpStatusCode;
    }
}
