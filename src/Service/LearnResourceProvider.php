<?php

declare(strict_types=1);

namespace B18Retro\Service;

interface LearnResourceProvider
{
    /**
     * Return a list of learning resources, or null when none are available yet.
     *
     * @return array<int, array{title: string, url: string}>|null
     */
    public function listResources(): ?array;
}
