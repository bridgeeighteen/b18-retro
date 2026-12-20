<?php

declare(strict_types=1);

namespace B18Retro\Service;

/**
 * First-phase placeholder: /wap/learn renders the "under construction" page.
 * Swap this implementation for one backed by an external repository later.
 */
final class NullLearnResourceProvider implements LearnResourceProvider
{
    public function listResources(): ?array
    {
        return null;
    }
}
