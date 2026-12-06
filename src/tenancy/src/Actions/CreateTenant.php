<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantCreated;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantDomainManager;

use function array_keys;
use function in_array;

class CreateTenant
{
    /**
     * Create the create-tenant action.
     */
    public function __construct(
        protected Repository $config,
        protected Dispatcher $events,
        protected TenancyManager $tenancy,
        protected TenantDomainManager $domains,
    ) {
    }

    /**
     * Create a tenant and its configured platform domains.
     *
     * @param array<string, mixed> $attributes
     */
    public function handle(
        array $attributes,
        TenantStatus $status = TenantStatus::Active,
    ): TenantContract&Model {
        if (! in_array($status, [
            TenantStatus::Provisioning,
            TenantStatus::Active,
        ], true)) {
            throw TenantLifecycleException::illegalInitialStatus($status);
        }

        $model = $this->tenantModel();
        $connection = $model->getConnection();

        return $connection->transaction(
            function () use (
                $model,
                $attributes,
                $status,
                $connection,
            ): TenantContract&Model {
                $tenant = $model->newInstance()
                    ->setConnection($connection->getName());
                $tenant->fill([
                    ...$attributes,
                    'status' => $status,
                    'settings' => $attributes['settings'] ?? [],
                ]);
                ModelPersistence::save($tenant);

                foreach (array_keys($this->config->array(
                    'tenancy.domains.platform_domains',
                )) as $key) {
                    $this->domains->addPlatform(
                        $tenant,
                        (string) $key,
                        $tenant->getTenantIdentifier(),
                    );
                }

                $connection->afterCommit(function () use ($tenant): void {
                    $this->tenancy->refreshTenant($tenant);

                    if ($this->events->hasListeners(TenantCreated::class)) {
                        $this->events->dispatch(new TenantCreated($tenant));
                    }
                });

                return $tenant;
            },
        );
    }

    /**
     * Create an instance of the configured tenant model.
     */
    protected function tenantModel(): Tenant
    {
        $class = $this->config->string('tenancy.tenant_model');

        return new $class;
    }
}
