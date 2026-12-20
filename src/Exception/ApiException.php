<?php

declare(strict_types=1);

namespace B18Retro\Exception;

use RuntimeException;
use Throwable;

/**
 * An error that is safe to expose to the client through the unified envelope.
 */
class ApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $details Internal diagnostics only; never serialized to clients.
     */
    public function __construct(
        private readonly int $status,
        private readonly string $errorCode,
        string $message = '',
        private readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, 0, $previous);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }
}
