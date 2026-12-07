<?php

namespace App\Service\Erp;

/**
 * The middleware could not be reached or answered with something unusable
 * (timeout, connection refused, non-2xx, invalid JSON, not a PDF).
 */
class ErpException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly ?int $httpStatus = null,
        private readonly ?string $responseBody = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }
}
