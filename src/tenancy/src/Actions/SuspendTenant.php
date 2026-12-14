<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantSuspended;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;

use function in_array;

class SuspendTenant
{
    /**
     * Create the suspend-tenant action.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Suspend a tenant.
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

            if ($locked->isLandlord()) {
                throw TenantLifecycleException::landlordTransition('SuspendTenant');
            }

            if ($locked->status === TenantStatus::Provisioning) {
                throw TenantLifecycleException::provisioningCancellation();
            }

            if (! in_array($locked->status, [TenantStatus::Active, TenantStatus::Maintenance], true)) {
                throw TenantLifecycleException::illegalTransition(
                    $locked->status,
                    TenantStatus::Suspended,
                    'SuspendTenant',
                    [TenantStatus::Active, TenantStatus::Maintenance],
                );
            }

            $locked->withLifecycleMutation(function () use ($locked): void {
                $locked->status = TenantStatus::Suspended;
                ModelPersistence::save($locked);
            });

            $connection->afterCommit(function () use ($locked): void {
                $this->tenancy->refreshTenant($locked);

                if ($this->events->hasListeners(TenantSuspended::class)) {
                    $this->events->dispatch(new TenantSuspended($locked));
                }
            });

            return $locked;
        });
    }
}
