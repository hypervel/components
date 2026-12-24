<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Arr;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Exceptions\TenantNotFoundException;
use Hypervel\Tenancy\Filesystem\TenantFilesystemDriver;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Support\ModelPersistence;

use function is_string;

class TenantSettings
{
    /**
     * Create the tenant-settings writer.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected TenancyManager $tenancy,
        protected TenantFilesystemDriver $filesystems,
    ) {
    }

    /**
     * Set a tenant setting by dot path.
     */
    public function set(
        (Model&TenantContract)|string $tenant,
        string $key,
        mixed $value,
    ): Model&TenantContract {
        return $this->mutate(
            $tenant,
            static function (array $settings) use ($key, $value): array {
                Arr::set($settings, $key, $value);

                return $settings;
            },
        );
    }

    /**
     * Forget a tenant setting by dot path.
     */
    public function forget(
        (Model&TenantContract)|string $tenant,
        string $key,
    ): Model&TenantContract {
        return $this->mutate(
            $tenant,
            static function (array $settings) use ($key): array {
                Arr::forget($settings, $key);

                return $settings;
            },
        );
    }

    /**
     * Replace a tenant's complete settings document.
     *
     * @param array<string, mixed> $settings
     */
    public function replace(
        (Model&TenantContract)|string $tenant,
        array $settings,
    ): Model&TenantContract {
        return $this->mutate(
            $tenant,
            static fn (): array => $settings,
        );
    }

    /**
     * Lock and mutate a tenant's settings document.
     *
     * @param Closure(array<string, mixed>): array<string, mixed> $mutator
     */
    protected function mutate(
        (Model&TenantContract)|string $tenant,
        Closure $mutator,
    ): Model&TenantContract {
        if (is_string($tenant)) {
            if (! Tenant::isCanonicalKey($tenant)) {
                throw TenantNotFoundException::forKey($tenant);
            }

            $query = $this->tenants->tenantSelection(includeLandlord: true)->whereKey($tenant);
        } else {
            $query = $tenant->newQuery()->whereKey($tenant->getTenantKey());
        }

        $connection = $query->getQuery()->getConnection();

        return $connection->transaction(function () use (
            $tenant,
            $query,
            $connection,
            $mutator,
        ): Model&TenantContract {
            $query->lockForUpdate();
            /** @var Model&TenantContract $locked */
            $locked = is_string($tenant)
                ? $query->first() ?? throw TenantNotFoundException::forKey($tenant)
                : $query->firstOrFail();

            $status = $locked->getTenantStatus();
            /** @var ?string $manifestHash */
            $manifestHash = $locked->getAttribute(
                'imported_manifest_hash',
            );

            $finalizing = Tenant::isWriteFrozenState($status, $manifestHash);
            if ($finalizing) {
                if ($status === TenantStatus::Archived) {
                    throw TenantArchivedException::forWrite($locked::class);
                }

                if (! $locked instanceof Tenant || ! $this->tenancy->captureState()?->isFinalizingImport($locked)) {
                    throw TenantLifecycleException::importShellWrite($locked::class);
                }
            }

            /** @var array<string, mixed> $settings */
            $settings = $locked->getAttribute('settings');
            $claimed = $finalizing && isset($locked->import_finalization['roots']);
            if ($claimed) {
                $this->filesystems->ensureImportRootsMatch($locked->import_finalization['roots']);
                $previous = clone $locked;
            } else {
                $pooledDisks = $this->filesystems->capturePooledDisks($locked);
            }

            $locked->setAttribute('settings', $mutator($settings));
            if ($finalizing) {
                $locked->withLifecycleMutation(static fn () => ModelPersistence::save($locked));
            } else {
                ModelPersistence::save($locked);
            }

            if ($claimed) {
                // Updating listeners may have changed the disk settings during the save.
                $pooledDisks = $this->filesystems->capturePooledDisks($previous, $locked);
            }

            $connection->afterCommit(function () use (
                $locked,
                $pooledDisks,
            ): void {
                try {
                    $this->filesystems
                        ->invalidatePooledDisks($pooledDisks);
                } finally {
                    $this->tenancy->refreshTenant($locked);
                }
            });

            return $locked;
        });
    }
}
