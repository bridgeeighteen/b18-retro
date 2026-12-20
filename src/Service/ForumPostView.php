<?php

declare(strict_types=1);

namespace B18Retro\Service;

final class ForumPostView
{
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly ?string $author,
        public readonly ?string $createdAt,
        public readonly ?string $editedAt,
        public readonly string $html,
        public readonly ?int $discussionId = null,
        public readonly ?int $number = null,
    ) {
    }

    /**
     * @return array{id: int, title: string, author: ?string, created_at: ?string, edited_at: ?string, html: string, discussion_id: ?int, number: ?int}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'author' => $this->author,
            'created_at' => $this->createdAt,
            'edited_at' => $this->editedAt,
            'html' => $this->html,
            'discussion_id' => $this->discussionId,
            'number' => $this->number,
        ];
    }

    /**
     * @param mixed $data
     */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data)) {
            return null;
        }
        foreach (['id', 'title', 'html'] as $required) {
            if (!isset($data[$required])) {
                return null;
            }
        }
        if (!is_int($data['id']) || !is_string($data['title']) || !is_string($data['html'])) {
            return null;
        }
        foreach (['author', 'created_at', 'edited_at'] as $nullable) {
            if (isset($data[$nullable]) && !is_string($data[$nullable])) {
                return null;
            }
        }
        foreach (['discussion_id', 'number'] as $nullableInt) {
            if (isset($data[$nullableInt]) && !is_int($data[$nullableInt])) {
                return null;
            }
        }

        return new self(
            $data['id'],
            $data['title'],
            $data['author'] ?? null,
            $data['created_at'] ?? null,
            $data['edited_at'] ?? null,
            $data['html'],
            $data['discussion_id'] ?? null,
            $data['number'] ?? null,
        );
    }
}
