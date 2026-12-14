<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Urls;

use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Tenancy\Resolution\DomainRole;

use function rtrim;
use function strtolower;

class TenantOriginGenerator
{
    /**
     * Create the tenant-origin generator.
     */
    public function __construct(
        protected UrlGenerator $urls,
    ) {
    }

    /**
     * Generate an origin from a canonically spelled hostname and role.
     */
    public function generate(string $hostname, DomainRole $role): string
    {
        $origin = $this->urls->formatScheme()
            . strtolower(rtrim($hostname, '.'));

        return $role->port === null
            ? $origin
            : "{$origin}:{$role->port}";
    }
}
