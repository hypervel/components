<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantArchived;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;
use Throwable;

use function in_array;

class ArchiveTenant
{
    /**
     * Create the archive-tenant action.
     */
    public function __construct(
        protected Repository $config,
        protected DataOperationLocks $locks,
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Archive a tenant and open its recovery window.
     */
    public function handle(Tenant $tenant): Tenant
    {
        $connection = $tenant->getConnection();
        $lease = $this->locks->acquire(
            $tenant->getTenantKey(),
            (string) Str::uuid7(),
        );
        $handedOff = false;

        try {
            return $connection->transaction(function () use (
                $tenant,
                $connection,
                $lease,
                &$handedOff,
            ): Tenant {
                /** @var Tenant $locked */
                $locked = $tenant->newQuery()
                    ->whereKey($tenant->getTenantKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->isLandlord()) {
                    throw TenantLifecycleException::landlordTransition('ArchiveTenant');
                }

                if ($locked->status === TenantStatus::Provisioning) {
                    throw TenantLifecycleException::provisioningCancellation();
                }

                if (! in_array($locked->status, [TenantStatus::Active, TenantStatus::Suspended, TenantStatus::Maintenance], true)) {
                    throw TenantLifecycleException::illegalTransition(
                        $locked->status,
                        TenantStatus::Archived,
                        'ArchiveTenant',
                        [TenantStatus::Active, TenantStatus::Suspended, TenantStatus::Maintenance],
                    );
                }

                $archivedAt = CarbonImmutable::now();

                $locked->withLifecycleMutation(function () use ($locked, $archivedAt): void {
                    $locked->status = TenantStatus::Archived;
                    $locked->archived_at = $archivedAt;
                    $locked->purge_eligible_at = $archivedAt->addDays(
                        $this->config->integer('tenancy.purge.grace_days'),
                    );
                    ModelPersistence::save($locked);
                });

                $this->locks->releaseAfterTransaction($connection, $lease);
                $handedOff = true;

                $connection->afterCommit(function () use ($locked): void {
                    $this->tenancy->refreshTenant($locked);

                    if ($this->events->hasListeners(TenantArchived::class)) {
                        $this->events->dispatch(new TenantArchived($locked));
                    }
                });

                return $locked;
            });
        } catch (Throwable $throwable) {
            if (! $handedOff) {
                $lease->release();
            }

            throw $throwable;
        }
    }
}
