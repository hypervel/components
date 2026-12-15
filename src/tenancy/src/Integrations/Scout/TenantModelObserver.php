<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Scout;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\ModelObserver;
use Hypervel\Tenancy\TenancyManager;

class TenantModelObserver extends ModelObserver
{
    /**
     * Create the tenant-aware Scout model observer.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected ScoutConfiguration $scout,
    ) {
        parent::__construct();
    }

    /**
     * Handle the saved event for the model.
     */
    public function saved(Model $model): void
    {
        if ($this->shouldSuppressSyncing($model)) {
            return;
        }

        parent::saved($model);
    }

    /**
     * Handle the deleted event for the model.
     */
    public function deleted(Model $model): void
    {
        if ($this->shouldSuppressSyncing($model)) {
            return;
        }

        parent::deleted($model);
    }

    /**
     * Handle the force deleted event for the model.
     */
    public function forceDeleted(Model $model): void
    {
        if ($this->shouldSuppressSyncing($model)) {
            return;
        }

        parent::forceDeleted($model);
    }

    /**
     * Determine whether search syncing should be skipped during tenant purge cleanup.
     *
     * The Scout cleaner removes the tenant's documents in bulk. A document synced
     * after that cleaner completes would never be deleted.
     */
    protected function shouldSuppressSyncing(Model $model): bool
    {
        return $this->tenancy->captureState()?->externalStateCleanup === true
            && $this->scout->isTenantScoped($model::class);
    }
}
