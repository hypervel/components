<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantRestored;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;
use Throwable;

class RestoreTenant
{
    /**
     * Create the restore-tenant action.
     */
    public function __construct(
        protected DataOperationLocks $locks,
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Restore an archived tenant to suspended state.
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
                    throw TenantLifecycleException::landlordTransition('RestoreTenant');
                }

                if ($locked->status !== TenantStatus::Archived) {
                    throw TenantLifecycleException::illegalTransition(
                        $locked->status,
                        TenantStatus::Suspended,
                        'RestoreTenant',
                        [TenantStatus::Archived],
                    );
                }

                if (! $locked->isRecoveryWindowOpen()) {
                    throw TenantLifecycleException::recoveryWindowClosed();
                }

                $locked->withLifecycleMutation(function () use ($locked): void {
                    $locked->status = TenantStatus::Suspended;
                    $locked->archived_at = null;
                    $locked->purge_eligible_at = null;
                    ModelPersistence::save($locked);
                });

                $this->locks->releaseAfterTransaction($connection, $lease);
                $handedOff = true;

                $connection->afterCommit(function () use ($locked): void {
                    $this->tenancy->refreshTenant($locked);

                    if ($this->events->hasListeners(TenantRestored::class)) {
                        $this->events->dispatch(new TenantRestored($locked));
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
