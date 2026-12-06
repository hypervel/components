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
        $target = is_string($tenant)
            ? $this->tenants->findByKey($tenant)
                ?? throw TenantNotFoundException::forKey($tenant)
            : $tenant;
        $connection = $target->getConnection();

        return $connection->transaction(function () use (
            $target,
            $connection,
            $mutator,
        ): Model&TenantContract {
            /** @var Model&TenantContract $locked */
            $locked = $target->newQuery()
                ->whereKey($target->getTenantKey())
                ->lockForUpdate()
                ->firstOrFail();

            $status = $locked->getTenantStatus();
            /** @var ?string $manifestHash */
            $manifestHash = $locked->getAttribute(
                'imported_manifest_hash',
            );

            if (Tenant::isWriteFrozenState(
                $status,
                $manifestHash,
            )) {
                if ($status === TenantStatus::Archived) {
                    throw TenantArchivedException::forWrite($locked::class);
                }

                throw TenantLifecycleException::importShellWrite(
                    $locked::class,
                );
            }

            /** @var array<string, mixed> $settings */
            $settings = $locked->getAttribute('settings');
            // Capture before mutation so commit invalidates pools built from the old settings.
            $pooledDisks = $this->filesystems
                ->capturePooledDisks($locked);

            $locked->setAttribute(
                'settings',
                $mutator($settings),
            );
            ModelPersistence::save($locked);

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
