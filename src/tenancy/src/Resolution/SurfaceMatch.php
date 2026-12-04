<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

final readonly class SurfaceMatch
{
    /**
     * Create a configured surface match.
     */
    public function __construct(
        public string $hostname,
        public DomainRole $role,
    ) {
    }

    /**
     * Determine whether the surface is the landlord boundary.
     */
    public function isLandlord(): bool
    {
        return $this->role->isLandlord();
    }
}
