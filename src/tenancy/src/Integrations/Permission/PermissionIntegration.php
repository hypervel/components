<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Permission;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Permission\Exceptions\PermissionPartitionAlreadyConfigured;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\TenancyManager;

use function class_exists;
use function is_a;

class PermissionIntegration
{
    /**
     * Create the Permission integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Register the permission row partition resolver.
     *
     * Permission stores the resolver in static worker-lifetime state and
     * requires it before the registrar or Gate is resolved.
     */
    #[BootOnly]
    public function register(): void
    {
        if (! class_exists(PermissionRegistrar::class)) {
            return;
        }

        try {
            PermissionRegistrar::resolvePartitionUsing(
                'tenant_id',
                fn (): ?string => $this->tenancy->tenantKey(),
            );
        } catch (PermissionPartitionAlreadyConfigured) {
            throw MisconfigurationException::because(
                'Permission row partitioning must be registered by tenancy before the Permission registrar or Gate is resolved. Remove any competing PermissionRegistrar::resolvePartitionUsing() call and ensure TenancyServiceProvider registers before code that resolves Permission services.',
            );
        }
    }

    /**
     * Validate the active Permission integration.
     */
    public function initialize(): void
    {
        if (! $this->app->providerIsLoaded(PermissionServiceProvider::class)) {
            return;
        }

        if (
            ! PermissionRegistrar::partitioningEnabled()
            || PermissionRegistrar::partitionColumn() !== 'tenant_id'
        ) {
            throw MisconfigurationException::because(
                'Permission must use tenancy row partitioning on [tenant_id]. Remove competing partition configuration and let TenancyServiceProvider register the Permission resolver before the registrar or Gate is resolved.',
            );
        }

        $role = $this->config->string('permission.models.role');
        $permission = $this->config->string(
            'permission.models.permission',
        );

        if (! is_a($role, Role::class, true)) {
            throw MisconfigurationException::because(
                "Permission role model [{$role}] must extend [" . Role::class . '] so tenant row partitioning covers role queries and assignments.',
            );
        }

        if (! is_a($permission, Permission::class, true)) {
            throw MisconfigurationException::because(
                "Permission model [{$permission}] must extend [" . Permission::class . '] so tenant row partitioning covers permission queries and assignments.',
            );
        }
    }
}
