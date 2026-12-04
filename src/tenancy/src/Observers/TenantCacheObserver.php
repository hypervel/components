<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Observers;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\TenantBindingFieldFormatter;
use Hypervel\Tenancy\TenantRepository;

class TenantCacheObserver
{
    /**
     * Create the tenant cache observer.
     */
    public function __construct(
        protected Repository $config,
        protected TenantRepository $repository,
        protected TenantBindingFieldFormatter $bindingFields,
    ) {
    }

    /**
     * Forget committed tenant snapshots and physical binding mappings.
     */
    public function saved(Tenant $tenant): void
    {
        $keys = [
            $this->repository->tenantCacheKey($tenant->getTenantKey()),
        ];
        $original = null;
        /** @var list<string> $fields */
        $fields = $this->config->array(
            'tenancy.resolvers.path.allowed_binding_fields',
        );

        foreach ($fields as $field) {
            if (
                $field === 'id'
                || $field === 'short_key'
                || ! $tenant->isDirty($field)
            ) {
                continue;
            }

            if ($tenant->getRawOriginal($field) !== null) {
                $original ??= $tenant->newInstance([], true)
                    ->setRawAttributes($tenant->getRawOriginal(), true);
                $oldKey = $this->bindingKeyFor($original, $field);

                if ($oldKey !== null) {
                    $keys[] = $oldKey;
                }
            }

            $newKey = $this->bindingKeyFor($tenant, $field);

            if ($newKey !== null) {
                $keys[] = $newKey;
            }
        }

        $tenant->getConnection()->afterCommit(
            fn () => $this->repository->forgetMany($keys),
        );
    }

    /**
     * Return the cache mapping for a populated physical binding field.
     */
    protected function bindingKeyFor(
        Tenant $tenant,
        string $field,
    ): ?string {
        if ($tenant->getAttribute($field) === null) {
            return null;
        }

        return $this->repository->bindingCacheKey(
            $field,
            $this->bindingFields->format($tenant, $field),
        );
    }
}
