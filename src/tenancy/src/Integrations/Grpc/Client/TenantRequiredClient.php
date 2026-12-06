<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Grpc\Client;

abstract class TenantRequiredClient extends TenantAwareClient
{
    /**
     * Determine whether this client requires tenant context.
     */
    protected function requiresTenant(): bool
    {
        return true;
    }
}
