<?php

declare(strict_types=1);

namespace Hypervel\Permission\Integrations\Tenancy;

use Closure;
use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Permission\Exceptions\PermissionPartitionAlreadyConfigured;
use Hypervel\Permission\Exceptions\PermissionPartitionNotResolved;
use Hypervel\Permission\Exceptions\PermissionPartitionViolation;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\PermissionPartition;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\TenantCacheInvalidator;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;

use function implode;
use function is_a;

class TenancyIntegration implements TenantCacheInvalidator
{
    /**
     * Create the Permission tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Register the permission row partition resolver and tenant adapter.
     *
     * Permission stores the resolver and adapter in static worker-lifetime state
     * and requires them before the registrar or Gate is resolved.
     */
    #[BootOnly]
    public function register(): void
    {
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

        PermissionRegistrar::useTenancyIntegration($this);
    }

    /**
     * Register booted validation for the Permission tenancy integration.
     */
    public function boot(): void
    {
        $this->app->booted(fn () => $this->initialize());
    }

    /**
     * Validate the active Permission integration.
     */
    public function initialize(): void
    {
        if (
            ! PermissionRegistrar::partitioningEnabled()
            || PermissionRegistrar::partitionColumn() !== 'tenant_id'
        ) {
            throw MisconfigurationException::because(
                'Permission must use tenancy row partitioning on [tenant_id]. Remove competing partition configuration and let TenancyServiceProvider register the Permission resolver before the registrar or Gate is resolved.',
            );
        }

        $role = $this->config->string('permission.models.role');
        $permission = $this->config->string('permission.models.permission');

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

        if (isset(class_uses_recursive($role)[TenantScoped::class])) {
            throw MisconfigurationException::because(
                "Permission role model [{$role}] must not use [" . TenantScoped::class . ']. Permission row partitioning already scopes role queries, pivots, and caches.',
            );
        }

        if (isset(class_uses_recursive($permission)[TenantScoped::class])) {
            throw MisconfigurationException::because(
                "Permission model [{$permission}] must not use [" . TenantScoped::class . ']. Permission row partitioning already scopes permission queries, pivots, and caches.',
            );
        }

        $configuredStore = $this->config->string('permission.cache.store', 'default');
        $rootStore = $configuredStore === 'default' ? null : $configuredStore;
        $cache = $this->app->make(CacheManager::class);
        $tenantStores = $cache->getStoreNamesForDriver('tenant', $rootStore);

        if ($tenantStores !== []) {
            $storeLabel = $rootStore ?? $cache->getDefaultDriver();
            $stores = implode(', ', $tenantStores);

            throw MisconfigurationException::because(
                "Permission cache store [{$storeLabel}] uses the [tenant] cache driver ({$stores}). Permission already partitions its cache keys by tenant and requires a shared cache store for migrations, shared-subject cleanup, and tenant data operations.",
            );
        }
    }

    /**
     * Ensure writes to the target permission partition are allowed for the active tenant.
     */
    public function ensureWriteAllowed(?PermissionPartition $partition, string $target): void
    {
        $currentKey = $this->tenancy->tenantKey();

        if ($currentKey === null) {
            throw PermissionPartitionNotResolved::forColumn('tenant_id');
        }

        if ($partition !== null && ! $partition->matches($currentKey)) {
            throw PermissionPartitionViolation::forContextMismatch($partition, $currentKey);
        }

        $this->tenancy->ensureTenantWriteAllowed($target);
    }

    /**
     * Run a callback under the target partition's ordinary tenant context.
     *
     * @param Closure(): void $callback
     */
    public function runForPartition(PermissionPartition $partition, Closure $callback): void
    {
        $state = $this->tenancy->captureState();

        if (
            $state !== null
            && ! $state->bypassed
            && ! $state->externalStateCleanup
            && $state->finalizingManifestHash === null
            && $partition->matches($state->tenantKey)
        ) {
            $callback();

            return;
        }

        $this->tenancy->forTenant((string) $partition->value, $callback);
    }

    /**
     * Evict cached Permission state for a tenant after committed bulk data changes.
     */
    public function invalidateTenantCache(string $tenantKey): void
    {
        $this->app->make(PermissionRegistrar::class)->evictPartitionCache(
            new PermissionPartition('tenant_id', $tenantKey),
        );
    }

    /**
     * Evict cached Permission state for all tenants.
     */
    public function evictAllTenantCaches(): void
    {
        $tenantModelClass = $this->config->string('tenancy.tenant_model');
        /** @var Tenant $tenantModel */
        $tenantModel = new $tenantModelClass;
        $tenantsTable = $tenantModel->getTable();
        $tenantKeyColumn = $tenantModel->getKeyName();
        $tenantConnection = $tenantModel->getConnection();
        $registrar = $this->app->make(PermissionRegistrar::class);

        $tenantConnection->table($tenantsTable)
            ->useWritePdo()
            ->select($tenantKeyColumn)
            ->chunkById(500, static function ($tenants) use ($registrar, $tenantKeyColumn): void {
                $partitions = [];

                foreach ($tenants as $tenant) {
                    $partitions[] = new PermissionPartition('tenant_id', (string) $tenant->{$tenantKeyColumn});
                }

                $registrar->evictPartitionCaches($partitions);
            }, $tenantKeyColumn);
    }
}
