<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantActivated;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;

use function in_array;

class ActivateTenant
{
    /**
     * Create the activate-tenant action.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Activate a tenant.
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

            if ($locked->status === TenantStatus::Provisioning
                && $locked->imported_manifest_hash !== null) {
                throw TenantLifecycleException::importShellActivation();
            }

            if (! in_array($locked->status, [TenantStatus::Provisioning, TenantStatus::Suspended], true)) {
                throw TenantLifecycleException::illegalTransition(
                    $locked->status,
                    TenantStatus::Active,
                    'ActivateTenant',
                    [TenantStatus::Provisioning, TenantStatus::Suspended],
                );
            }

            $locked->withLifecycleMutation(function () use ($locked): void {
                $locked->status = TenantStatus::Active;
                $locked->activated_at = CarbonImmutable::now()->ceilSecond();
                ModelPersistence::save($locked);
            });

            $connection->afterCommit(function () use ($locked): void {
                $this->tenancy->refreshTenant($locked);

                if ($this->events->hasListeners(TenantActivated::class)) {
                    $this->events->dispatch(new TenantActivated($locked));
                }
            });

            return $locked;
        });
    }
}
