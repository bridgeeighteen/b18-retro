<?php

declare(strict_types=1);

namespace B18Retro\Service;

final class FlarumAuthSession
{
    public function __construct(
        public readonly string $token,
        public readonly int $userId,
        public readonly string $username,
        public readonly ?string $displayName = null,
    ) {
    }
}
