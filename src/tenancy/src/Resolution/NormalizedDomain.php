<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

final readonly class NormalizedDomain
{
    /**
     * Create a normalized tenant domain.
     */
    public function __construct(
        public string $hostname,
        public string $registrableDomain,
    ) {
    }
}
