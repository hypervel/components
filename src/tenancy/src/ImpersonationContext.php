<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

final readonly class ImpersonationContext
{
    /**
     * Create the current impersonation context.
     */
    public function __construct(
        public string $sourceActorType,
        public string $sourceActorId,
        public string $tokenId,
    ) {
    }
}
