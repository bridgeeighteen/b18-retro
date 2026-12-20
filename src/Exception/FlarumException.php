<?php

declare(strict_types=1);

namespace B18Retro\Exception;

/**
 * A Flarum API error mapped to the gateway's own status/code.
 * The raw upstream status/message is retained for activation detection.
 */
final class FlarumException extends ApiException
{
    public function __construct(
        int $status,
        string $errorCode,
        string $message,
        private readonly int $upstreamStatus = 0,
        private readonly string $upstreamCode = '',
    ) {
        parent::__construct($status, $errorCode, $message, [
            'upstream_status' => $upstreamStatus,
            'upstream_code' => $upstreamCode,
        ]);
    }

    public function getUpstreamStatus(): int
    {
        return $this->upstreamStatus;
    }

    public function getUpstreamCode(): string
    {
        return $this->upstreamCode;
    }
}
