<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console\Concerns;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenantDomainManager;

/**
 * @property TenantDomainManager $domains
 *
 * @internal
 *
 * @phpstan-require-extends Command
 */
trait ResolvesDomainArgument
{
    /**
     * Resolve the command's domain argument.
     */
    protected function domainArgument(): TenantDomain
    {
        $identifier = (string) $this->argument('domain');
        $domain = $this->domains->find($identifier);

        if ($domain === null) {
            $this->fail("Domain [{$identifier}] was not found.");
        }

        return $domain;
    }
}
