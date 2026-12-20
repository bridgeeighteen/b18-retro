<?php

declare(strict_types=1);

namespace B18Retro\Service;

final class FlarumDiscussion
{
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly ?int $firstPostId,
        public readonly int $commentCount,
        public readonly ?string $lastPostedAt,
    ) {
    }
}
