<?php

declare(strict_types=1);

namespace B18Retro\Service;

final class FlarumLoginOutcome
{
    public const COMPLETED = 'completed';
    public const PENDING_EMAIL_ACTIVATION = 'pending_email_activation';

    public function __construct(
        public readonly string $forumStatus,
        public readonly ?string $loginToken,
        public readonly ?bool $isActivated,
    ) {
    }

    public function isPendingActivation(): bool
    {
        return $this->forumStatus === self::PENDING_EMAIL_ACTIVATION;
    }
}
