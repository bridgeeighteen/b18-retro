<?php

declare(strict_types=1);

namespace B18Retro\Service;

final class FlarumUser
{
    public function __construct(
        public readonly int $id,
        public readonly ?bool $isActivated,
        public readonly ?string $username = null,
        public readonly ?string $displayName = null,
    ) {
    }
}
