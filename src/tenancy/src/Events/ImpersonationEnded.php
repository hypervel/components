<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

class ImpersonationEnded
{
    /**
     * Create an impersonation-ended event.
     */
    public function __construct(
        public readonly string $tokenId,
        public readonly string $tenantKey,
        public readonly string $sourceActorType,
        public readonly string $sourceActorId,
    ) {
    }
}
