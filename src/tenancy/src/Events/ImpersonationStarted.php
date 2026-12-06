<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

class ImpersonationStarted
{
    /**
     * Create an impersonation-started event.
     */
    public function __construct(
        public readonly string $tokenId,
        public readonly string $tenantKey,
        public readonly string $sourceActorType,
        public readonly string $sourceActorId,
        public readonly string $userId,
    ) {
    }
}
