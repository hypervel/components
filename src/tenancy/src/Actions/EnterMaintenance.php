<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantEnteredMaintenance;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;

class EnterMaintenance
{
    /**
     * Create the enter-maintenance action.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Put a tenant into maintenance.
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

            if ($locked->status !== TenantStatus::Active) {
                throw TenantLifecycleException::illegalTransition(
                    $locked->status,
                    TenantStatus::Maintenance,
                    'EnterMaintenance',
                    [TenantStatus::Active],
                );
            }

            $locked->withLifecycleMutation(function () use ($locked): void {
                $locked->status = TenantStatus::Maintenance;
                ModelPersistence::save($locked);
            });

            $connection->afterCommit(function () use ($locked): void {
                $this->tenancy->refreshTenant($locked);

                if ($this->events->hasListeners(TenantEnteredMaintenance::class)) {
                    $this->events->dispatch(new TenantEnteredMaintenance($locked));
                }
            });

            return $locked;
        });
    }
}
