<?php

declare(strict_types=1);

namespace Hypervel\Scout\Integrations\Tenancy;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Integrations\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;

class TenantScoutIndexPurger implements TenantExternalStateCleaner
{
    /**
     * Create the tenant Scout index purger.
     */
    public function __construct(
        protected ScoutConfiguration $scout,
    ) {
    }

    /**
     * Validate search-index ownership and purge engine capabilities.
     */
    public function validate(): void
    {
        $this->scout->validate(requirePurgeCapability: true);
    }

    /**
     * Remove a tenant's documents from package-managed search indexes.
     *
     * The caller (TenantPurger) establishes the target tenant before invoking
     * clean(), so Scout's terminal preparer independently verifies the explicit
     * tenant filter.
     */
    public function clean(Model&Tenant $tenant): TenantExternalStateCleanupResult
    {
        foreach ($this->scout->models() as $modelClass => $model) {
            $engine = $model->searchableUsing();

            if (! $this->scout->ensurePartitionedEngine($engine, $modelClass)) {
                continue;
            }

            if (! $engine instanceof DeletesByFilter) {
                throw TenantScoutException::unsupportedPurgeEngine($modelClass, $engine::class);
            }

            // Purge must include soft-deleted documents and ignore app or model search defaults.
            $builder = (new Builder(
                model: $model,
                query: '',
                softDelete: false,
            ))->where(
                ScoutConfiguration::TENANT_FIELD,
                $tenant->getTenantKey(),
            );
            $builder->explicitFiltersOnly = true;

            $engine->deleteByFilter($builder);
        }

        return TenantExternalStateCleanupResult::complete();
    }
}
