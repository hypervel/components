<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Observers;

use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenantRepository;

use function is_string;

class TenantDomainCacheObserver
{
    /**
     * Create the tenant-domain cache observer.
     */
    public function __construct(protected TenantRepository $repository)
    {
    }

    /**
     * Forget committed domain and primary-hostname records.
     */
    public function saved(TenantDomain $domain): void
    {
        $this->forgetAfterCommit($domain, includeCurrent: true);
    }

    public function counterUpdated(TenantDomain $domain): void
    {
        $this->forgetAfterCommit($domain, includeCurrent: true);
    }

    /**
     * Forget deleted domain and primary-hostname records.
     */
    public function deleted(TenantDomain $domain): void
    {
        $this->forgetAfterCommit($domain, includeCurrent: false);
    }

    /**
     * Capture exact cache keys before model originals are synchronized.
     */
    protected function forgetAfterCommit(
        TenantDomain $domain,
        bool $includeCurrent,
    ): void {
        $keys = [];
        $oldHostname = $domain->getRawOriginal('domain');
        $oldTenantKey = $domain->getRawOriginal('tenant_id');
        $oldType = $domain->getRawOriginal('type');

        if (is_string($oldHostname) && $oldHostname !== '') {
            $keys[] = $this->repository->domainCacheKey($oldHostname);
        }

        if (is_string($oldTenantKey) && is_string($oldType)) {
            $keys[] = $this->repository->primaryHostnameCacheKey(
                $oldTenantKey,
                $oldType,
            );
        }

        if ($includeCurrent) {
            $hostname = $domain->getAttribute('domain');
            $tenantKey = $domain->getAttribute('tenant_id');
            $type = $domain->getAttribute('type');

            if (is_string($hostname) && $hostname !== '') {
                $keys[] = $this->repository->domainCacheKey($hostname);
            }

            if (is_string($tenantKey) && is_string($type)) {
                $keys[] = $this->repository->primaryHostnameCacheKey(
                    $tenantKey,
                    $type,
                );
            }
        }

        $domain->getConnection()->afterCommit(
            fn () => $this->repository->forgetMany($keys),
        );
    }
}
