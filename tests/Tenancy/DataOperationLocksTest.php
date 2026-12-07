<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use RuntimeException;

class DataOperationLocksTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert operation leases use the canonical name, TTL, and supplied owner.
     */
    public function testAcquiresAnOperationLease(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);

        $lease = $locks->acquire('tenant-a', 'operation-a');
        $record = $store->getLockRecord('tenancy:data:tenant-a');

        $this->assertSame('operation-a', $lease->owner());
        $this->assertSame('operation-a', $record['owner']);
        $this->assertGreaterThanOrEqual(
            7199,
            $record['expiresAt']->getTimestamp()
                - CarbonImmutable::now()->getTimestamp(),
        );
    }

    /**
     * Assert an existing tenant operation is rejected with remediation.
     */
    public function testRejectsASecondOperationForTheSameTenant(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);
        $locks->acquire('tenant-a', 'operation-a');

        try {
            $locks->acquire('tenant-a', 'operation-b');

            $this->fail('The second tenant operation should have thrown.');
        } catch (TenantDataOperationException $exception) {
            $this->assertStringContainsString(
                'Wait for or investigate the running or failed job',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                '7200 seconds',
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert different tenants do not contend for the operation lease.
     */
    public function testOperationLeasesAreIndependentByTenant(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);

        $first = $locks->acquire('tenant-a', 'operation-a');
        $second = $locks->acquire('tenant-b', 'operation-b');

        $this->assertSame('operation-a', $first->owner());
        $this->assertSame('operation-b', $second->owner());
    }

    /**
     * Assert restoring a lease re-extends its TTL rather than only checking ownership.
     */
    public function testRestoreRefreshesTheOperationLeaseWithTheConfiguredTtl(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);
        $lease = $locks->acquire('tenant-a', 'operation-a');

        $store->putLockRecord('tenancy:data:tenant-a', [
            'owner' => $lease->owner(),
            'expiresAt' => CarbonImmutable::now()->addSeconds(5),
        ]);

        $restored = $locks->restore('tenant-a', 'operation-a');

        $this->assertInstanceOf(RefreshableLock::class, $restored);
        $this->assertGreaterThanOrEqual(
            7199,
            $restored->getRemainingLifetime(),
        );
    }

    /**
     * Assert restoring a missing or expired lease reports lease loss.
     */
    public function testRestoreReturnsNullWhenTheOperationLeaseIsLost(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);

        $this->assertNull(
            $locks->restore('tenant-a', 'operation-a'),
        );
    }

    /**
     * Assert archive-prefix leases serialize one configured disk and normalized prefix.
     */
    public function testArchivePrefixLeasesUseTheCapturedDiskAndNormalizedPath(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);
        $first = $locks->acquireExportPath(
            'exports',
            TenantArchivePath::from('archives//tenant-a/'),
            'operation-a',
        );

        $this->assertSame('operation-a', $first->owner());
        $this->assertNotNull(
            $store->getLockRecord(
                'tenancy:export-path:2e022d6cd066d9a482064d7d1c59924f',
            ),
        );

        try {
            $locks->acquireExportPath(
                'exports',
                TenantArchivePath::from('archives/tenant-a'),
                'operation-b',
            );

            $this->fail('The normalized archive path did not contend.');
        } catch (TenantDataOperationException $exception) {
            $this->assertStringContainsString(
                'Archive path [archives/tenant-a]',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                'disk [exports]',
                $exception->getMessage(),
            );
        }

        $otherDisk = $locks->acquireExportPath(
            'backups',
            TenantArchivePath::from('archives/tenant-a'),
            'operation-c',
        );

        $this->assertSame('operation-c', $otherDisk->owner());
    }

    /**
     * Assert restoring an archive-prefix lease refreshes only its exact owner.
     */
    public function testRestoresAndRefreshesAnArchivePrefixLease(): void
    {
        $locks = $this->locks(new ArrayStore);
        $path = TenantArchivePath::from('archives/tenant-a');

        $locks->acquireExportPath('exports', $path, 'operation-a');

        $restored = $locks->restoreExportPath(
            'exports',
            $path,
            'operation-a',
        );

        $this->assertInstanceOf(RefreshableLock::class, $restored);
        $this->assertGreaterThanOrEqual(
            7199,
            $restored->getRemainingLifetime(),
        );
        $this->assertNull(
            $locks->restoreExportPath(
                'exports',
                $path,
                'operation-b',
            ),
        );
    }

    /**
     * Assert delivery locks use a generated owner and the timeout margin.
     */
    public function testAcquiresThePerDeliveryMutex(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);

        $delivery = $locks->acquireDelivery(
            'tenant-a',
            'operation-a',
        );
        $record = $store->getLockRecord(
            'tenancy:data:tenant-a:op:operation-a:delivery',
        );

        $this->assertInstanceOf(Lock::class, $delivery);
        $this->assertNotSame('operation-a', $delivery->owner());
        $this->assertSame($delivery->owner(), $record['owner']);
        $this->assertGreaterThanOrEqual(
            3659,
            $record['expiresAt']->getTimestamp()
                - CarbonImmutable::now()->getTimestamp(),
        );
        $this->assertNull(
            $locks->acquireDelivery('tenant-a', 'operation-a'),
        );
    }

    /**
     * Assert a committed transaction releases its operation lease.
     */
    public function testReleasesAnOperationLeaseAfterCommit(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);
        $connection = $this->transactionConnection();

        $connection->transaction(function (Connection $connection) use (
            $locks,
            $store,
        ): void {
            $lease = $locks->acquire('tenant-a', 'operation-a');
            $locks->releaseAfterTransaction($connection, $lease);

            $this->assertNotNull(
                $store->getLockRecord('tenancy:data:tenant-a'),
            );
        });

        $this->assertNull(
            $store->getLockRecord('tenancy:data:tenant-a'),
        );
    }

    /**
     * Assert a rolled-back transaction releases its operation lease.
     */
    public function testReleasesAnOperationLeaseAfterRollback(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);
        $connection = $this->transactionConnection();

        $connection->beginTransaction();
        $lease = $locks->acquire('tenant-a', 'operation-a');
        $locks->releaseAfterTransaction($connection, $lease);

        $this->assertNotNull(
            $store->getLockRecord('tenancy:data:tenant-a'),
        );

        $connection->rollBack();

        $this->assertNull(
            $store->getLockRecord('tenancy:data:tenant-a'),
        );
    }

    /**
     * Assert an inner commit retains the lease until the outer commit.
     */
    public function testRetainsAnOperationLeaseUntilTheOutermostCommit(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);
        $connection = $this->transactionConnection();

        $connection->beginTransaction();
        $connection->transaction(
            function (Connection $connection) use ($locks): void {
                $lease = $locks->acquire(
                    'tenant-a',
                    'operation-a',
                );
                $locks->releaseAfterTransaction($connection, $lease);
            },
        );

        $this->assertNotNull(
            $store->getLockRecord('tenancy:data:tenant-a'),
        );

        $connection->commit();

        $this->assertNull(
            $store->getLockRecord('tenancy:data:tenant-a'),
        );
    }

    /**
     * Assert an inner commit retains the lease until the outer rollback.
     */
    public function testRetainsAnOperationLeaseUntilTheOutermostRollback(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);
        $connection = $this->transactionConnection();

        $connection->beginTransaction();
        $connection->transaction(
            function (Connection $connection) use ($locks): void {
                $lease = $locks->acquire(
                    'tenant-a',
                    'operation-a',
                );
                $locks->releaseAfterTransaction($connection, $lease);
            },
        );

        $this->assertNotNull(
            $store->getLockRecord('tenancy:data:tenant-a'),
        );

        $connection->rollBack();

        $this->assertNull(
            $store->getLockRecord('tenancy:data:tenant-a'),
        );
    }

    /**
     * Assert a later sibling rollback does not release the operation lease.
     */
    public function testRetainsAnOperationLeaseAcrossASiblingRollback(): void
    {
        $store = new ArrayStore;
        $locks = $this->locks($store);
        $connection = $this->transactionConnection();

        $connection->beginTransaction();
        $connection->transaction(
            function (Connection $connection) use ($locks): void {
                $lease = $locks->acquire(
                    'tenant-a',
                    'operation-a',
                );
                $locks->releaseAfterTransaction($connection, $lease);
            },
        );

        try {
            $connection->transaction(
                static fn (): never => throw new RuntimeException(
                    'sibling failed',
                ),
            );
        } catch (RuntimeException $exception) {
            $this->assertSame('sibling failed', $exception->getMessage());
        }

        $this->assertNotNull(
            $store->getLockRecord('tenancy:data:tenant-a'),
        );

        $connection->commit();

        $this->assertNull(
            $store->getLockRecord('tenancy:data:tenant-a'),
        );
    }

    /**
     * Assert the configured store must expose the native lock contract.
     */
    public function testRejectsAStoreThatDoesNotProvideLocks(): void
    {
        $store = Double::for(Store::class)->strict();

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('does not provide locks');

        $this->locks($store)->acquire('tenant-a', 'operation-a');
    }

    /**
     * Assert operation acquisition requires a refreshable lease handle.
     */
    public function testRejectsANonRefreshableLeaseOnAcquire(): void
    {
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $store->expects('lock')
            ->returns(Double::for(Lock::class)->strict());

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must create refreshable operation locks',
        );

        $this->locks($store)->acquire('tenant-a', 'operation-a');
    }

    /**
     * Assert operation restoration requires a refreshable lease handle.
     */
    public function testRejectsANonRefreshableLeaseOnRestore(): void
    {
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $store->expects('restoreLock')
            ->returns(Double::for(Lock::class)->strict());

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must create refreshable operation locks',
        );

        $this->locks($store)->restore('tenant-a', 'operation-a');
    }

    /**
     * Create a lock service over the given store.
     */
    protected function locks(Store $store): DataOperationLocks
    {
        $cache = Double::for(CacheFactory::class)->strict();
        $cache->allows('store')
            ->with('locks')
            ->returns(new CacheRepository($store));

        return new DataOperationLocks(
            new Repository([
                'tenancy' => [
                    'data_operations' => [
                        'lock_store' => 'locks',
                        'timeout' => 3600,
                        'overlap_expire_after' => 7200,
                    ],
                ],
            ]),
            $cache,
        );
    }

    /**
     * Create a managed SQLite transaction connection.
     */
    protected function transactionConnection(): Connection
    {
        $connection = new SQLiteConnection(
            new PDO('sqlite::memory:'),
            ':memory:',
            '',
            ['name' => 'default', 'driver' => 'sqlite'],
        );
        $connection->setTransactionManager(
            new DatabaseTransactionsManager,
        );

        return $connection;
    }
}
