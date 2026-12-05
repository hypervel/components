<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantEarlyPurgeAuthorized;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;
use Throwable;

class CloseRecoveryWindow
{
    /**
     * Create the close-recovery-window action.
     */
    public function __construct(
        protected DataOperationLocks $locks,
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Irreversibly close an archived tenant's recovery window.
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
                    throw TenantLifecycleException::landlordTransition('CloseRecoveryWindow');
                }

                if ($locked->status !== TenantStatus::Archived) {
                    throw TenantLifecycleException::illegalTransition(
                        $locked->status,
                        TenantStatus::Archived,
                        'CloseRecoveryWindow',
                        [TenantStatus::Archived],
                    );
                }

                $closedAt = CarbonImmutable::now();

                if (! $locked->isRecoveryWindowOpen()) {
                    throw TenantLifecycleException::recoveryWindowClosed();
                }

                $locked->withLifecycleMutation(function () use ($locked, $closedAt): void {
                    $locked->purge_eligible_at = $closedAt;
                    ModelPersistence::save($locked);
                });

                $this->locks->releaseAfterTransaction($connection, $lease);
                $handedOff = true;

                $connection->afterCommit(function () use ($locked): void {
                    $this->tenancy->refreshTenant($locked);
                    $this->events->dispatch(
                        new TenantEarlyPurgeAuthorized($locked->getTenantKey()),
                    );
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
