<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantExitedMaintenance;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;

class ExitMaintenance
{
    /**
     * Create the exit-maintenance action.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Return a tenant from maintenance to active service.
     */
    public function handle(Tenant $tenant): Tenant
    {
        $connection = $tenant->getConnection();

        return $connection->transaction(function () use ($tenant, $connection): Tenant {
            /** @var Tenant $locked */
            $locked = $tenant->newQuery()
                ->whereKey($tenant->getTenantKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== TenantStatus::Maintenance) {
                throw TenantLifecycleException::illegalTransition(
                    $locked->status,
                    TenantStatus::Active,
                    'ExitMaintenance',
                    [TenantStatus::Maintenance],
                );
            }

            $locked->withLifecycleMutation(function () use ($locked): void {
                $locked->status = TenantStatus::Active;
                ModelPersistence::save($locked);
            });

            $connection->afterCommit(function () use ($locked): void {
                $this->tenancy->refreshTenant($locked);

                if ($this->events->hasListeners(TenantExitedMaintenance::class)) {
                    $this->events->dispatch(new TenantExitedMaintenance($locked));
                }
            });

            return $locked;
        });
    }
}
