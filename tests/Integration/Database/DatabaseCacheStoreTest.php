<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Cache\DatabaseStore;
use Hypervel\Cache\Repository;
use Hypervel\Database\Events\TransactionCommitted;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\Attributes\WithMigration;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_key_exists;
use function array_keys;
use function count;
use function in_array;
use function serialize;
use function str_repeat;
use function time;

#[WithMigration('cache')]
class DatabaseCacheStoreTest extends DatabaseTestCase
{
    public function testPruneCommandChecksAllStoresBeforeDeletingExpiredEntries(): void
    {
        $this->insertToCacheTable('expired', 'old', -60);
        $this->insertToCacheTable('live', 'current');
        config([
            'cache.default' => 'file',
            'cache.pruning.database.enabled' => false,
            'cache.pruning.database.stores' => ['outer', 'secondary'],
            'cache.stores.secondary' => config()->array('cache.stores.database'),
            'cache.stores.inner' => ['driver' => 'stack', 'stores' => ['array', 'database']],
            'cache.stores.outer' => ['driver' => 'stack', 'stores' => ['inner', 'secondary']],
        ]);

        $this->artisan('cache:prune-db-expired outer database secondary array')->assertFailed();
        $this->assertDatabaseHas($this->getCacheTableName(), ['key' => $this->withCachePrefix('expired')]);

        $this->artisan('cache:prune-db-expired')
            ->assertOutputContains('Successfully pruned 1 expired cache entries.')->assertSuccessful();
        $this->assertDatabaseMissing($this->getCacheTableName(), ['key' => $this->withCachePrefix('expired')]);
        $this->assertDatabaseHas($this->getCacheTableName(), ['key' => $this->withCachePrefix('live')]);
    }

    #[RequiresDatabase('sqlite')]
    public function testPrunesExpiredPagesFromAStoreWithoutRowid(): void
    {
        DB::statement('create table keyed_cache (key text primary key, expiration integer, value text) without rowid');
        DB::statement("with recursive keys(i) as (values(1) union all select i + 1 from keys where i < 1001) insert into keyed_cache select i, 0, 'old' from keys");
        DB::table('keyed_cache')->insert(['key' => 'live', 'expiration' => time() + 3600, 'value' => 'current']);

        $store = new DatabaseStore(resolver: app('db'), connectionName: config()->string('database.default'), table: 'keyed_cache');

        $this->assertSame(1001, $store->pruneExpired());
        $this->assertSame(['live'], DB::table('keyed_cache')->pluck('key')->all());
    }

    public function testValueCanStoreNewCache(): void
    {
        $store = $this->getStore();

        $store->put('foo', 'bar', 60);

        $this->assertSame('bar', $store->get('foo'));
    }

    public function testLongKeysAndLockOwnersPreserveTrailingSpaces(): void
    {
        $store = new DatabaseStore(app('db'), config()->string('database.default'), $this->getCacheTableName(), lockTable: $this->getLocksTableName());
        $key = str_repeat('a', 255);
        $longer = $key . ' ';

        $store->put($key, 'first', 60);
        $store->put($longer, 'second', 60);
        $this->assertSame([$key => 'first', $longer => 'second'], $store->many([$key, $longer]));

        $lock = $store->lock($longer, 60, $longer);
        $this->assertTrue($lock->get());
        $this->assertFalse($store->restoreLock($longer, $key)->release());
        $this->assertTrue($lock->release());
    }

    public function testSerializedValuesPreserveBinaryBytes(): void
    {
        $store = $this->getStore();

        foreach (["a\xffb", "a\0b"] as $index => $value) {
            $this->assertTrue($store->tryPut("put-{$index}", $value, 60));
            $this->assertSame($value, $store->get("put-{$index}"));
            $this->assertTrue($store->add("add-{$index}", $value, 60));
            $this->assertSame($value, $store->get("add-{$index}"));
        }
    }

    public function testPutOperationShouldNotStoreExpired(): void
    {
        $store = $this->getStore();

        $store->put('foo', 'bar', 0);

        $this->assertDatabaseMissing($this->getCacheTableName(), ['key' => $this->withCachePrefix('foo')]);
    }

    public function testValueCanUpdateExistCache(): void
    {
        $store = $this->getStore();

        $store->put('foo', 'bar', 60);
        $store->put('foo', 'new-bar', 60);

        $this->assertSame('new-bar', $store->get('foo'));
    }

    public function testValueCanUpdateExistCacheInTransaction(): void
    {
        $store = $this->getStore();

        $store->put('foo', 'bar', 60);

        DB::beginTransaction();
        $store->put('foo', 'new-bar', 60);
        DB::commit();

        $this->assertSame('new-bar', $store->get('foo'));
    }

    public function testAddOperationShouldNotStoreExpired(): void
    {
        $store = $this->getStore();

        $result = $store->add('foo', 'bar', 0);

        $this->assertFalse($result);
        $this->assertDatabaseMissing($this->getCacheTableName(), ['key' => $this->withCachePrefix('foo')]);
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    public function testOverlongKeysCannotCreateTruncatedEntries(): void
    {
        $store = new DatabaseStore(app('db'), config()->string('database.default'), $this->getCacheTableName(), 'p');
        $key = str_repeat('a', 1020);

        foreach ([
            fn () => $store->add($key, 'value', 60),
            fn () => $store->putMany(['valid' => 'first', $key => 'second'], 60),
        ] as $write) {
            try {
                $write();
                $this->fail('The overlong cache key was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('1021 bytes. Maximum is 1020.', $exception->getMessage());
            }
        }

        $this->assertSame(0, DB::table($this->getCacheTableName())->count());
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    public function testSerializedValueCannotExceedMediumBlobCapacity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Serialized cache value is 16777216 bytes. Maximum is 16777215.');

        $this->getStore()->put('large', str_repeat('x', 16_777_202), 60);
    }

    public function testAddOperationCanStoreNewCache(): void
    {
        $store = $this->getStore();

        $result = $store->add('foo', 'bar', 60);

        $this->assertTrue($result);
        $this->assertSame('bar', $store->get('foo'));
    }

    public function testAddOperationShouldNotUpdateExistCache(): void
    {
        $store = $this->getStore();

        $store->add('foo', 'bar', 60);
        $result = $store->add('foo', 'new-bar', 60);

        $this->assertFalse($result);
        $this->assertSame('bar', $store->get('foo'));
    }

    public function testAddOperationShouldNotUpdateExistCacheInTransaction(): void
    {
        $store = $this->getStore();

        $store->add('foo', 'bar', 60);

        DB::beginTransaction();
        $result = $store->add('foo', 'new-bar', 60);
        DB::commit();

        $this->assertFalse($result);
        $this->assertSame('bar', $store->get('foo'));
    }

    public function testAddOperationCanUpdateIfCacheExpired(): void
    {
        $store = $this->getStore();

        $this->insertToCacheTable('foo', 'bar', 0);
        $result = $store->add('foo', 'new-bar', 60);

        $this->assertTrue($result);
        $this->assertSame('new-bar', $store->get('foo'));
    }

    public function testAddOperationCanUpdateIfCacheExpiredInTransaction(): void
    {
        $store = $this->getStore();

        $this->insertToCacheTable('foo', 'bar', 0);

        DB::beginTransaction();
        $result = $store->add('foo', 'new-bar', 60);
        DB::commit();

        $this->assertTrue($result);
        $this->assertSame('new-bar', $store->get('foo'));
    }

    public function testIncrementOperationCanStoreInitialValue(): void
    {
        $this->freezeSecond();

        $store = $this->getStore();

        $this->assertSame(1, $store->increment('foo'));

        $this->assertSame(1, $store->get('foo'));
        $this->assertDatabaseHas($this->getCacheTableName(), [
            'key' => $this->withCachePrefix('foo'),
            'expiration' => CarbonImmutable::now()->getTimestamp() + 315360000,
        ]);
    }

    public function testDecrementOperationCanStoreInitialValue(): void
    {
        $store = $this->getStore();

        $this->assertSame(-1, $store->increment('foo', -1));

        $this->assertSame(-1, $store->get('foo'));
    }

    public function testIncrementOperationWithSimulatedRaceCondition(): void
    {
        $store = $this->getStore();

        $added = false;

        // The lookup of the missing item has committed, so this insert takes the place
        // of another process adding the item before the store adds its initial value.
        Event::listen(TransactionCommitted::class, function () use (&$added): void {
            if (! $added) {
                $added = true;

                $this->insertToCacheTable('foo', 5);
            }
        });

        $this->assertSame(6, $store->increment('foo'));

        $this->assertSame(6, $store->get('foo'));
    }

    public function testIncrementOperationResetsExpiredValue(): void
    {
        $this->freezeSecond();

        $store = $this->getStore();

        $this->insertToCacheTable('foo', 5, 0);

        $this->assertSame(1, $store->increment('foo'));

        $this->assertSame(1, $store->get('foo'));
        $this->assertDatabaseHas($this->getCacheTableName(), [
            'key' => $this->withCachePrefix('foo'),
            'expiration' => CarbonImmutable::now()->getTimestamp() + 315360000,
        ]);
    }

    public function testDecrementOperationResetsExpiredValue(): void
    {
        $store = $this->getStore();

        $this->insertToCacheTable('foo', 5, 0);

        $this->assertSame(-1, $store->increment('foo', -1));

        $this->assertSame(-1, $store->get('foo'));
    }

    public function testIncrementOperationResetsExpiredNonNumericValue(): void
    {
        $store = $this->getStore();

        $this->insertToCacheTable('foo', 'bar', 0);

        $this->assertSame(1, $store->increment('foo'));

        $this->assertSame(1, $store->get('foo'));
    }

    public function testIncrementOperationKeepsExpirationOfUnexpiredValue(): void
    {
        $this->freezeSecond();

        $store = $this->getStore();

        $store->put('foo', 5, 60);

        $this->assertSame(6, $store->increment('foo'));

        $this->assertDatabaseHas($this->getCacheTableName(), [
            'key' => $this->withCachePrefix('foo'),
            'expiration' => CarbonImmutable::now()->getTimestamp() + 60,
        ]);
    }

    public function testTouchDistinguishesUnchangedExpiryFromMissingAndExpiredRows(): void
    {
        $this->freezeSecond();
        $store = $this->getStore();
        $store->put('live', null, 30);
        $this->insertToCacheTable('expired', 1, 0);
        $queries = in_array($this->driver, ['mysql', 'mariadb'], true) ? 2 : 1;

        $this->assertSame(1, $this->countQueries(fn () => $this->assertTrue($store->touch('live', 60))));
        $this->assertSame($queries, $this->countQueries(fn () => $this->assertTrue($store->touch('live', 60))));
        $this->assertSame($queries, $this->countQueries(fn () => $this->assertFalse($store->touch('expired', 60))));
        $this->assertSame($queries, $this->countQueries(fn () => $this->assertFalse($store->touch('missing', 60))));
    }

    public function testGetOperationReturnNullIfExpired(): void
    {
        $store = $this->getStore();

        $this->insertToCacheTable('foo', 'bar', 0);

        $result = $store->get('foo');

        $this->assertNull($result);
    }

    public function testGetOperationCanDeleteExpired(): void
    {
        $store = $this->getStore();

        $this->insertToCacheTable('foo', 'bar', 0);

        $store->get('foo');

        $this->assertDatabaseMissing($this->getCacheTableName(), ['key' => $this->withCachePrefix('foo')]);
    }

    public function testForgetIfExpiredOperationCanDeleteExpired(): void
    {
        $store = $this->getStore();

        $this->insertToCacheTable('foo', 'bar', 0);

        $store->getStore()->forgetIfExpired('foo');

        $this->assertDatabaseMissing($this->getCacheTableName(), ['key' => $this->withCachePrefix('foo')]);
    }

    public function testForgetIfExpiredOperationShouldNotDeleteUnExpired(): void
    {
        $store = $this->getStore();

        $store->put('foo', 'bar', 60);

        $store->getStore()->forgetIfExpired('foo');

        $this->assertDatabaseHas($this->getCacheTableName(), ['key' => $this->withCachePrefix('foo')]);
    }

    public function testMany(): void
    {
        $this->insertToCacheTable('first', 'a', 60);
        $this->insertToCacheTable('second', 'b', 60);

        $store = $this->getStore();

        $this->assertEquals([
            'first' => 'a',
            'second' => 'b',
            'third' => null,
        ], $store->get(['first', 'second', 'third']));

        $this->assertEquals([
            'first' => 'a',
            'second' => 'b',
            'third' => null,
        ], $store->many(['first', 'second', 'third']));
    }

    public function testManyMatchesNumericStringKeysExactlyAndInRequestOrder(): void
    {
        $store = new DatabaseStore(app('db'), config()->string('database.default'), $this->getCacheTableName());
        $store->putMany(['01' => 'padded', '1' => 'one', '1e0' => 'exponent'], 60);

        $this->assertSame([
            '1e0' => 'exponent',
            '001' => null,
            1 => 'one',
            '01' => 'padded',
        ], $store->many(['1e0', '001', '1', '01', '1']));
    }

    public function testManyWithExpiredKeys(): void
    {
        $this->insertToCacheTable('first', 'a', 0);
        $this->insertToCacheTable('second', 'b', 60);

        $this->assertEquals([
            'first' => null,
            'second' => 'b',
            'third' => null,
        ], $this->getStore()->many(['first', 'second', 'third']));

        $this->assertDatabaseMissing($this->getCacheTableName(), ['key' => $this->withCachePrefix('first')]);
    }

    public function testManyAsAssociativeArray(): void
    {
        $this->insertToCacheTable('first', 'cached', 60);

        $result = $this->getStore()->many([
            'first' => 'aa',
            'second' => 'bb',
            'third',
        ]);

        $this->assertEquals([
            'first' => 'cached',
            'second' => 'bb',
            'third' => null,
        ], $result);
    }

    public function testPutMany(): void
    {
        $store = $this->getStore();

        $store->putMany($data = [
            'first' => 'a',
            'second' => 'b',
        ], 60);

        $this->assertEquals($data, $store->many(['first', 'second']));
        $this->assertDatabaseHas($this->getCacheTableName(), [
            'key' => $this->withCachePrefix('first'),
            'value' => serialize('a'),
        ]);
        $this->assertDatabaseHas($this->getCacheTableName(), [
            'key' => $this->withCachePrefix('second'),
            'value' => serialize('b'),
        ]);
    }

    public function testPutManyForeverWritesAllValuesInOneQuery(): void
    {
        $store = $this->getStore();

        $queries = $this->countQueries(fn () => $this->assertTrue($store->tryPutMany(['first' => 'a', 'second' => 'b', 'third' => 'c'], ttl: null)));

        $this->assertSame(1, $queries);
        $this->assertSame(['first' => 'a', 'second' => 'b', 'third' => 'c'], $store->many(['first', 'second', 'third']));
        $this->assertGreaterThan(
            CarbonImmutable::now()->addYears(9)->getTimestamp(),
            DB::table($this->getCacheTableName())->where('key', $this->withCachePrefix('third'))->value('expiration')
        );
    }

    public function testForgetManyRemovesAllKeysInOneQuery(): void
    {
        $store = $this->getStore();
        $this->insertToCacheTable('first', 'a');
        $this->insertToCacheTable('second', 'b');
        $this->insertToCacheTable('third', 'c');

        $queries = $this->countQueries(fn () => $store->forgetMany(['first', 'second', 'first']));

        $this->assertSame(1, $queries);
        $this->assertSame(['first' => null, 'second' => null, 'third' => 'c'], $store->many(['first', 'second', 'third']));
    }

    public function testManyValuesAreWrittenAndDeletedInChunks(): void
    {
        $store = $this->getStore();
        $values = [];

        for ($i = 1; $i <= 600; ++$i) {
            $values["key-{$i}"] = "value-{$i}";
        }

        $this->assertSame(3, $this->countQueries(fn () => $this->assertTrue($store->tryPutMany($values, ttl: null))));
        $this->assertSame(600, DB::table($this->getCacheTableName())->count());

        $this->assertSame(3, $this->countQueries(fn () => $store->forgetMany(array_keys($values))));
        $this->assertSame(0, DB::table($this->getCacheTableName())->count());
    }

    #[TestWith([DatabaseCacheSingleKeyOverride::class])]
    #[TestWith([DatabaseCacheBulkOverride::class])]
    public function testStoreOverridesPreserveMixedPerKeyOutcomes(string $storeClass): void
    {
        $repository = new Repository(new $storeClass(app('db'), config()->string('database.default'), $this->getCacheTableName(), $this->withCachePrefix('')));

        $this->assertFalse($repository->tryPutMany(['reserved' => 'a', 'ordinary' => 'b'], ttl: null));
        $this->assertSame(['reserved' => null, 'ordinary' => 'b'], $repository->many(['reserved', 'ordinary']));

        $this->insertToCacheTable('reserved', 'original');
        try {
            $repository->forgetMany(['reserved', 'ordinary']);
            $this->fail('Expected the store to reject forgetMany().');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('rejected forgetMany()', $exception->getMessage());
        }
        $this->assertSame(['reserved' => 'original', 'ordinary' => null], $repository->many(['reserved', 'ordinary']));
    }

    public function testResolvingSQLiteConnectionDoesNotThrowExceptions(): void
    {
        $originalConfiguration = config('database');

        app('config')->set('database.default', 'sqlite');
        app('config')->set('database.connections.sqlite.database', __DIR__ . '/non-existing-file');

        $store = $this->getStore();
        $this->assertInstanceOf(SQLiteConnection::class, $store->getStore()->getConnection());

        app('config')->set('database', $originalConfiguration);
    }

    public function testFlushOnlyDeletesValuesAndLocksWithTheLiteralPrefix(): void
    {
        $store = new DatabaseStore(app('db'), config()->string('database.default'), $this->getCacheTableName(), 'App!%_😀', $this->getLocksTableName(), lockLottery: []);
        $other = new DatabaseStore(app('db'), config()->string('database.default'), $this->getCacheTableName(), '', $this->getLocksTableName(), lockLottery: []);
        $unrelated = ['app!%_😀k', 'Ápp!%_😀k', 'App!xy😀k', 'App!%_😁k'];
        foreach ($unrelated as $key) {
            $other->put($key, 'kept', 60);
            $this->assertTrue($other->lock($key, 60)->get());
        }

        $store->put('k ', 'space', 60);
        $store->put('k', 'clear', 60);
        $this->assertSame('space', $store->get('k '));
        $this->assertTrue($store->lock('k', 60)->get());
        $this->assertSame('clear', $store->get('k'));
        $this->assertSame(1, $this->countQueries($store->flush(...)));
        $this->assertNull($store->get('k'));
        $this->assertFalse($store->lock('k', 60)->get());
        $this->assertSame(1, $this->countQueries($store->flushLocks(...)));
        $this->assertTrue($store->lock('k', 60)->get());

        foreach ($unrelated as $key) {
            $this->assertSame('kept', $other->get($key));
            $this->assertFalse($other->lock($key, 60)->get());
        }
    }

    public function testLocksCanBeFlushed(): void
    {
        $store = $this->getStore();

        $store->lock('lock-1', 60)->acquire();
        $store->lock('lock-2', 60)->acquire();
        $store->lock('lock-3', 60)->acquire();

        $store->flushLocks();

        $this->assertTrue($store->lock('lock-1', 60)->acquire());
        $this->assertTrue($store->lock('lock-2', 60)->acquire());
        $this->assertTrue($store->lock('lock-3', 60)->acquire());
    }

    public function testFlushLocksDoesNotAffectCacheEntries(): void
    {
        $store = $this->getStore();

        $store->put('foo', 'bar', 60);
        $store->lock('lock-1', 60)->acquire();

        $store->flushLocks();

        $this->assertSame('bar', $store->get('foo'));
        $this->assertDatabaseHas($this->getCacheTableName(), ['key' => $this->withCachePrefix('foo')]);
    }

    public function testFlushLocksRemovesExpiredLocksToo(): void
    {
        $store = $this->getStore();

        $this->insertToLocksTable('stale-lock', 'owner', 0);
        $store->lock('active-lock', 60)->acquire();

        $store->flushLocks();

        $this->assertTrue($store->lock('active-lock', 60)->acquire());
        $this->assertDatabaseMissing($this->getLocksTableName(), ['key' => $this->withCachePrefix('stale-lock')]);
    }

    public function testSupportsFlushingLocksReturnsTrueWhenTablesAreDifferent(): void
    {
        $store = new DatabaseStore(
            resolver: app('db'),
            connectionName: config()->string('database.default'),
            table: $this->getCacheTableName(),
            lockTable: $this->getLocksTableName(),
        );

        $this->assertTrue($store->supportsFlushingLocks());
    }

    public function testSupportsFlushingLocksReturnsFalseWhenTablesAreTheSame(): void
    {
        $store = new DatabaseStore(
            resolver: app('db'),
            connectionName: config()->string('database.default'),
            table: $this->getCacheTableName(),
            lockTable: $this->getCacheTableName(),
        );

        $this->assertFalse($store->supportsFlushingLocks());
    }

    public function testFlushLocksThrowsExceptionWhenTablesAreTheSame(): void
    {
        $store = new DatabaseStore(
            resolver: app('db'),
            connectionName: config()->string('database.default'),
            table: $this->getCacheTableName(),
            lockTable: $this->getCacheTableName(),
        );

        $this->expectException(RuntimeException::class);

        $store->flushLocks();
    }

    protected function getStore(): Repository
    {
        return Cache::store('database');
    }

    /**
     * Count queries on the database cache store's connection.
     */
    protected function countQueries(callable $callback): int
    {
        $connection = $this->getStore()->getStore()->getConnection();

        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $callback();

            return count($connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
        }
    }

    protected function getCacheTableName(): string
    {
        return config('cache.stores.database.table');
    }

    protected function getLocksTableName(): string
    {
        return config('cache.stores.database.lock_table') ?: 'cache_locks';
    }

    protected function withCachePrefix(string $key): string
    {
        return config('cache.prefix') . $key;
    }

    protected function insertToCacheTable(string $key, mixed $value, int $ttl = 60): void
    {
        DB::table($this->getCacheTableName())
            ->insert(
                [
                    'key' => $this->withCachePrefix($key),
                    'value' => serialize($value),
                    'expiration' => CarbonImmutable::now()->addSeconds($ttl)->getTimestamp(),
                ]
            );
    }

    protected function insertToLocksTable(string $key, string $owner, int $ttl = 60): void
    {
        DB::table($this->getLocksTableName())
            ->insert(
                [
                    'key' => $this->withCachePrefix($key),
                    'owner' => $owner,
                    'expiration' => CarbonImmutable::now()->addSeconds($ttl)->getTimestamp(),
                ]
            );
    }
}

class DatabaseCacheSingleKeyOverride extends DatabaseStore
{
    /**
     * Store an item unless its key is reserved.
     */
    public function put(string $key, mixed $value, int $seconds): bool
    {
        return $key !== 'reserved' && parent::put($key, $value, $seconds);
    }

    /**
     * Remove an item unless its key is reserved.
     */
    public function forget(string $key): bool
    {
        return $key !== 'reserved' && parent::forget($key);
    }
}

class DatabaseCacheBulkOverride extends DatabaseStore
{
    /**
     * Store the items unless the batch includes a reserved key.
     */
    public function putMany(array $values, int $seconds): bool
    {
        return ! array_key_exists('reserved', $values) && parent::putMany($values, $seconds);
    }

    /**
     * Remove the items unless the batch includes a reserved key.
     */
    protected function forgetMany(array $keys): bool
    {
        return ! in_array('reserved', $keys, true) && parent::forgetMany($keys);
    }
}
