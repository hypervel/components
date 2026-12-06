<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Http\Request;

class TenantResolutionFailed
{
    /**
     * Create a tenant-resolution-failed event.
     */
    public function __construct(
        public readonly Request $request,
        public readonly string $resolver,
    ) {
    }
}
