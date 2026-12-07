<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Connection;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;

use function hash_final;
use function hash_init;
use function hash_update;
use function pack;
use function strlen;

class DataOperationLocks
{
    /**
     * The configured lock store.
     */
    protected readonly LockProvider $store;

    /**
     * The configured lock store name.
     */
    protected readonly string $storeName;

    /**
     * The operation lease lifetime in seconds.
     */
    protected readonly int $leaseSeconds;

    /**
     * The delivery mutex lifetime in seconds.
     */
    protected readonly int $deliverySeconds;

    /**
     * Create the data-operation lock service.
     */
    public function __construct(
        Repository $config,
        CacheFactory $cache,
    ) {
        $this->storeName = $config->string(
            'tenancy.data_operations.lock_store',
        );
        $this->leaseSeconds = $config->integer(
            'tenancy.data_operations.overlap_expire_after',
        );
        $this->deliverySeconds = $config->integer(
            'tenancy.data_operations.timeout',
        ) + DataOperationPreflight::SAFETY_MARGIN_SECONDS;

        $store = $cache->store($this->storeName)->getStore();

        if (! $store instanceof LockProvider || ! $store->supportsLocks()) {
            throw MisconfigurationException::because(
                "data_operations.lock_store [{$this->storeName}] does not provide locks.",
            );
        }

        $this->store = $store;
    }

    /**
     * Acquire the tenant's data-operation lease.
     */
    public function acquire(
        string $tenantKey,
        string $operationUuid,
    ): RefreshableLock {
        $lock = $this->refreshable(
            $this->store->lock(
                $this->operationName($tenantKey),
                $this->leaseSeconds,
                $operationUuid,
            ),
        );

        if (! $lock->acquire()) {
            throw TenantDataOperationException::alreadyRunning(
                $tenantKey,
                $this->leaseSeconds,
            );
        }

        return $lock;
    }

    /**
     * Restore and refresh the tenant's data-operation lease.
     */
    public function restore(
        string $tenantKey,
        string $operationUuid,
    ): ?RefreshableLock {
        $lock = $this->refreshable(
            $this->store->restoreLock(
                $this->operationName($tenantKey),
                $operationUuid,
            ),
        );

        return $lock->refresh($this->leaseSeconds) ? $lock : null;
    }

    /**
     * Acquire an archive-prefix lease.
     */
    public function acquireExportPath(
        string $disk,
        TenantArchivePath $path,
        string $operationUuid,
    ): RefreshableLock {
        $lock = $this->refreshable(
            $this->store->lock(
                $this->exportPathName($disk, $path),
                $this->leaseSeconds,
                $operationUuid,
            ),
        );

        if (! $lock->acquire()) {
            throw TenantDataOperationException::exportPathInUse(
                $disk,
                $path->prefix,
                $this->leaseSeconds,
            );
        }

        return $lock;
    }

    /**
     * Restore and refresh an archive-prefix lease.
     */
    public function restoreExportPath(
        string $disk,
        TenantArchivePath $path,
        string $operationUuid,
    ): ?RefreshableLock {
        $lock = $this->refreshable(
            $this->store->restoreLock(
                $this->exportPathName($disk, $path),
                $operationUuid,
            ),
        );

        return $lock->refresh($this->leaseSeconds) ? $lock : null;
    }

    /**
     * Acquire the operation's per-delivery mutex.
     */
    public function acquireDelivery(
        string $tenantKey,
        string $operationUuid,
    ): ?Lock {
        $lock = $this->store->lock(
            "tenancy:data:{$tenantKey}:op:{$operationUuid}:delivery",
            $this->deliverySeconds,
        );

        return $lock->acquire() ? $lock : null;
    }

    /**
     * Release an operation lease after the transaction's final outcome.
     */
    public function releaseAfterTransaction(
        Connection $connection,
        RefreshableLock $lock,
    ): void {
        $release = static function () use ($lock): void {
            $lock->release();
        };

        $connection->afterRollBack($release);
        $connection->afterCommit($release);
    }

    /**
     * Return the canonical operation-lock name.
     */
    protected function operationName(string $tenantKey): string
    {
        return "tenancy:data:{$tenantKey}";
    }

    /**
     * Return the canonical archive-prefix lock name.
     */
    protected function exportPathName(
        string $disk,
        TenantArchivePath $path,
    ): string {
        $context = hash_init('xxh128');

        foreach (['tenant-export-path-v1', $disk, $path->prefix] as $part) {
            hash_update($context, pack('N', strlen($part)));
            hash_update($context, $part);
        }

        return 'tenancy:export-path:' . hash_final($context);
    }

    /**
     * Require a refreshable operation-lock handle.
     */
    protected function refreshable(Lock $lock): RefreshableLock
    {
        if (! $lock instanceof RefreshableLock) {
            throw MisconfigurationException::because(
                "data_operations.lock_store [{$this->storeName}] must create refreshable operation locks.",
            );
        }

        return $lock;
    }
}
