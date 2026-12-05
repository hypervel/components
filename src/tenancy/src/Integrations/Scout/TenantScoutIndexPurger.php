<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Scout;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Engines\TypesenseEngine;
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
     * Validate declared search-index ownership and engine support.
     */
    public function validate(): void
    {
        $this->scout->validate();
    }

    /**
     * Remove a tenant's documents from package-managed search indexes.
     *
     * The purger establishes the target tenant first so Scout's terminal
     * preparer independently verifies the explicit tenant filter.
     */
    public function clean(Model&Tenant $tenant): TenantExternalStateCleanupResult
    {
        foreach ($this->scout->declaredModels() as $modelClass => $model) {
            $engine = $model->searchableUsing();
            $driver = $this->scout->externalDriver(
                $engine,
                $modelClass,
            );

            if ($driver === null) {
                continue;
            }

            /** @var DeletesByFilter $engine */
            // Purge must include soft-deleted documents, so it bypasses Model::search().
            $builder = new Builder(
                model: $model,
                query: '',
                softDelete: false,
            );
            $builder->where(
                ScoutConfiguration::TENANT_FIELD,
                $tenant->getTenantKey(),
            );

            if ($engine instanceof TypesenseEngine) {
                // A model-level search filter must not narrow tenant erasure.
                $builder->options(['filter_by' => '']);
            }

            $engine->deleteByFilter($builder);
        }

        return TenantExternalStateCleanupResult::complete();
    }
}
