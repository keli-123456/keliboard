<?php

namespace App\Exceptions;

use RuntimeException;

class TicketAiProviderException extends RuntimeException
{
    public function __construct(
        private readonly string $providerErrorCode,
        public readonly ?string $responseIssue = null,
        public readonly ?int $retryAfter = null
    ) {
        parent::__construct('Ticket AI provider error: ' . $providerErrorCode);
    }

    public function errorCode(): string
    {
        return $this->providerErrorCode;
    }

    public function retryable(): bool
    {
        return in_array($this->providerErrorCode, ['connection', 'timeout', 'rate_limited', 'upstream', 'circuit_open'], true);
    }
}
