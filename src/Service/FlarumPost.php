<?php

declare(strict_types=1);

namespace B18Retro\Service;

final class FlarumPost
{
    public function __construct(
        public readonly int $id,
        public readonly string $content,
        public readonly string $contentHtml,
        public readonly ?string $editedAt,
        public readonly ?string $createdAt,
        public readonly ?string $author,
        public readonly ?string $discussionTitle,
        public readonly ?int $discussionId,
        public readonly ?int $number = null,
    ) {
    }
}
