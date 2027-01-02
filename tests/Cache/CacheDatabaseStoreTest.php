<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use __PHP_Incomplete_Class;
use Closure;
use Hypervel\Cache\DatabaseStore;
use Hypervel\Cache\SerializableClassPolicy;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\PostgresConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Grammars\PostgresGrammar;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Tests\Cache\Fixtures\CanceledDeserialization;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;

use function base64_encode;
use function count;
use function is_array;
use function is_int;
use function serialize;
use function time;

class CacheDatabaseStoreTest extends TestCase
{
    use VerifiesDoubles;

    public function testNullIsReturnedWhenItemNotFound(): void
    {
        [$store, $table] = $this->getStore();
        $table->expects('whereIn')->with('key', ['prefixfoo'])->returns($table);
        $table->expects('get')->returns(new Collection);

        $this->assertNull($store->get('foo'));
    }

    public function testNullIsReturnedAndItemDeletedWhenItemIsExpired(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        [$store, $table] = $this->getStore();

        $table->expects('whereIn')->with('key', ['prefixfoo'])->times(2)->returns($table);
        $table->expects('get')->returns(new Collection([(object) [
            'key' => 'prefixfoo',
            'value' => serialize('bar'),
            'expiration' => $now->copy()->subSeconds(10)->getTimestamp(),
        ]]));

        $table->expects('where')->with('expiration', '<=', $now->getTimestamp())->returns($table);
        $table->expects('delete');

        $this->assertNull($store->get('foo'));
    }

    public function testDecryptedValueIsReturnedWhenItemIsValid(): void
    {
        [$store, $table] = $this->getStore();
        $table->expects('whereIn')->with('key', ['prefixfoo'])->returns($table);
        $table->expects('get')->returns(new Collection([(object) ['key' => 'prefixfoo', 'value' => serialize('bar'), 'expiration' => 999999999999999]]));

        $this->assertSame('bar', $store->get('foo'));
    }

    public function testSerializableClassesControlCachedObjects(): void
    {
        [$denyingStore, $denyingTable] = $this->getStore(false);
        [$allowingStore, $allowingTable] = $this->getStore([stdClass::class]);

        foreach ([$denyingTable, $allowingTable] as $table) {
            $table->expects('whereIn')->with('key', ['prefixfoo'])->returns($table);
            $table->expects('get')->returns(new Collection([(object) [
                'key' => 'prefixfoo',
                'value' => serialize(new stdClass),
                'expiration' => 999999999999999,
            ]]));
        }

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $denyingStore->get('foo'));
        $this->assertInstanceOf(stdClass::class, $allowingStore->get('foo'));
    }

    public function testSerializableClassPolicyControlsCachedObjects(): void
    {
        [$denyingStore, $denyingTable] = $this->getStore(
            serializableClassPolicy: new SerializableClassPolicy(static fn (): false => false),
        );
        [$allowingStore, $allowingTable] = $this->getStore(
            serializableClassPolicy: new SerializableClassPolicy(static fn (): array => [stdClass::class]),
        );

        foreach ([$denyingTable, $allowingTable] as $table) {
            $table->expects('whereIn')->with('key', ['prefixfoo'])->returns($table);
            $table->expects('get')->returns(new Collection([(object) [
                'key' => 'prefixfoo',
                'value' => serialize(new stdClass),
                'expiration' => 999999999999999,
            ]]));
        }

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $denyingStore->get('foo'));
        $this->assertInstanceOf(stdClass::class, $allowingStore->get('foo'));
    }

    public function testValueIsReturnedOnPostgres(): void
    {
        [$store, $table] = $this->getPostgresStore();
        $table->expects('whereIn')->with('key', ['prefixfoo'])->returns($table);
        $table->expects('get')->returns(new Collection([(object) ['key' => 'prefixfoo', 'value' => base64_encode(serialize('bar')), 'expiration' => 999999999999999]]));

        $this->assertSame('bar', $store->get('foo'));
    }

    public function testValueIsReturnedOnSqlite(): void
    {
        [$store, $table] = $this->getSqliteStore();
        $table->expects('whereIn')->with('key', ['prefixfoo'])->returns($table);
        $table->expects('get')->returns(new Collection([(object) ['key' => 'prefixfoo', 'value' => base64_encode(serialize("\0bar\0")), 'expiration' => 999999999999999]]));

        $this->assertSame("\0bar\0", $store->get('foo'));
    }

    public function testManyReturnsMultipleItems(): void
    {
        [$store, $table] = $this->getStore();
        $table->expects('whereIn')
            ->with('key', ['prefixfoo', 'prefixbar', 'prefixbaz'])
            ->returns($table);

        $table->expects('get')->returns(new Collection([
            (object) [
                'key' => 'prefixfoo',
                'value' => serialize('bar'),
                'expiration' => 999999999999999,
            ],
            (object) [
                'key' => 'prefixbaz',
                'value' => serialize('qux'),
                'expiration' => 999999999999999,
            ],
        ]));

        $results = $store->many(['foo', 'bar', 'baz']);

        $this->assertSame([
            'foo' => 'bar',
            'bar' => null,
            'baz' => 'qux',
        ], $results);
    }

    public function testValueIsUpserted(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(1));

        [$store, $table] = $this->getStore();
        $table->expects('upsert')->with([['key' => 'prefixfoo', 'value' => serialize('bar'), 'expiration' => 61]], 'key')->returns(1);

        $result = $store->put('foo', 'bar', 60);
        $this->assertTrue($result);
    }

    public function testValueIsUpsertedOnPostgres(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(1));

        [$store, $table] = $this->getPostgresStore();
        $table->expects('upsert')->with([['key' => 'prefixfoo', 'value' => base64_encode(serialize("\0")), 'expiration' => 61]], 'key')->returns(1);

        $result = $store->put('foo', "\0", 60);
        $this->assertTrue($result);
    }

    public function testValueIsUpsertedOnSqlite(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(1));

        [$store, $table] = $this->getSqliteStore();
        $table->expects('upsert')->with([['key' => 'prefixfoo', 'value' => base64_encode(serialize("\0")), 'expiration' => 61]], 'key')->returns(1);

        $result = $store->put('foo', "\0", 60);
        $this->assertTrue($result);
    }

    public function testManyItemsCanBeStoredAtOnce(): void
    {
        [$store, $table] = $this->getStore();

        $table->expects('upsert')->with(Argument::satisfies(function (mixed $arg): bool {
            return is_array($arg)
                && count($arg) === 2
                && $arg[0]['key'] === 'prefixfoo'
                && $arg[0]['value'] === serialize('bar')
                && is_int($arg[0]['expiration'])
                && $arg[1]['key'] === 'prefixbaz'
                && $arg[1]['value'] === serialize('qux')
                && is_int($arg[1]['expiration']);
        }), 'key')->returns(2);

        $result = $store->putMany(['foo' => 'bar', 'baz' => 'qux'], 10);
        $this->assertTrue($result);
    }

    public function testPutManyReturnsTrueForEmptyInputWithoutUpserting(): void
    {
        [$store, $table] = $this->getStore();

        $table->expects('upsert')->never();

        $this->assertTrue($store->putMany([], 10));
    }

    public function testPutManyReturnsTrueWhenUpsertAffectsNoRows(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(1));

        [$store, $table] = $this->getStore();
        $table->expects('upsert')->with([['key' => 'prefixfoo', 'value' => serialize('bar'), 'expiration' => 61]], 'key')->returns(0);

        $this->assertTrue($store->putMany(['foo' => 'bar'], 60));
    }

    public function testPutReturnsTrueWhenDelegatedUpsertAffectsNoRows(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(1));

        [$store, $table] = $this->getStore();
        $table->expects('upsert')->with([['key' => 'prefixfoo', 'value' => serialize('bar'), 'expiration' => 61]], 'key')->returns(0);

        $this->assertTrue($store->put('foo', 'bar', 60));
    }

    public function testAddRejectsZeroLifetimeBeforeQuerying(): void
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $store = new DatabaseStore($resolver, 'default', 'cache');

        $this->expectException(InvalidArgumentException::class);
        $store->add('foo', 'bar', 0);
    }

    public function testAddOnlyAddsIfKeyDoesntExist(): void
    {
        [$store, $table] = $this->getStore();

        $table->expects('where')->with('key', 'prefixfoo');
        $table->expects('value')->with('expiration')->returns(null);

        $table->expects('insertOrIgnore')->with(Argument::satisfies(function (mixed $arg): bool {
            return is_array($arg)
                && $arg['key'] === 'prefixfoo'
                && $arg['value'] === serialize('bar')
                && is_int($arg['expiration']);
        }))->returns(1);

        $this->assertTrue($store->add('foo', 'bar', 10));
    }

    public function testCacheReadsAndConditionalWritesIgnoreStaleReplicaRows(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(100));
        $writer = new PDO('sqlite::memory:');
        $reader = new PDO('sqlite::memory:');
        foreach ([$writer, $reader] as $database) {
            $database->exec('create table cache (key text primary key, value text, expiration integer)');
        }

        $reader->exec("insert into cache values ('key', 'i:1;', 200)");
        $connection = new SQLiteConnection($writer, ':memory:');
        $connection->setReadPdo($reader);
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->returns($connection);
        $store = new DatabaseStore($resolver, 'cache', 'cache');

        $this->assertNull($store->get('key'));
        $this->assertTrue($store->add('key', 2, 10));
        $this->assertSame(['key' => 2, 'missing' => null], $store->many(['key', 'missing']));
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(110));
        $this->assertTrue($store->add('key', 3, null));
        $this->assertSame(3, $store->get('key'));
    }

    public function testFractionalSecondWritesNeverExpireBeforeRequestedDeadline(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1000.900000'));

        [$store, $table] = $this->getStore();

        $table->expects('upsert')->with([
            ['key' => 'prefixfoo', 'value' => serialize('bar'), 'expiration' => 1002],
        ], 'key')->returns(1);

        $this->assertTrue($store->put('foo', 'bar', 1));

        $table->expects('where')->with('key', 'prefixnew');
        $table->expects('value')->with('expiration')->returns(null);
        $table->expects('insertOrIgnore')->with([
            'key' => 'prefixnew',
            'value' => serialize('value'),
            'expiration' => 1002,
        ])->returns(1);

        $this->assertTrue($store->add('new', 'value', 1));

        $table->expects('where')->with('key', '=', 'prefixtouched')->returns($table);
        $table->expects('where')->with('expiration', '>', 1000)->returns($table);
        $table->expects('update')->with(['expiration' => 1002])->returns(1);

        $this->assertTrue($store->touch('touched', 1));
    }

    public function testAddReturnsFalseIfKeyExists(): void
    {
        [$store, $table] = $this->getStore();
        $table->expects('where')->with('key', 'prefixfoo');
        $table->expects('value')->with('expiration')->returns(PHP_INT_MAX);

        $this->assertFalse($store->add('foo', fn () => 'cannot be serialized', 10));
    }

    public function testForeverCallsStoreItemWithReallyLongTime(): void
    {
        $store = $this->getMockBuilder(DatabaseStore::class)
            ->onlyMethods(['put'])
            ->setConstructorArgs($this->getMocks())
            ->getMock();

        $store->expects($this->once())
            ->method('put')
            ->with('foo', 'bar', 315360000)
            ->willReturn(true);

        $result = $store->forever('foo', 'bar');
        $this->assertTrue($result);
    }

    public function testItemsMayBeRemovedFromCache(): void
    {
        [$store, $table] = $this->getStore();
        $table->expects('whereIn')->with('key', ['prefixfoo'])->returns($table);
        $table->expects('delete');

        $store->forget('foo');
    }

    #[TestWith(['UTF-16be', 'aÿ', 'aĀtwo'])]
    #[TestWith(['UTF-16le', 'app:', 'appк'])]
    public function testFlushPreservesAdjacentPrefixesInUtf16Databases(string $encoding, string $prefix, string $unrelated): void
    {
        $database = new PDO('sqlite::memory:');
        $database->exec("pragma encoding = '{$encoding}'");
        $database->exec('create table cache (key text primary key, value text, expiration integer)');
        $connection = new SQLiteConnection($database, ':memory:', config: ['driver' => 'sqlite']);
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->returns($connection);
        $store = new DatabaseStore($resolver, 'cache', 'cache');
        $store->putMany([$prefix . 'one' => 1, $unrelated => 2], 60);
        (new DatabaseStore($resolver, 'cache', 'cache', $prefix))->flush();

        $this->assertSame([$unrelated], $connection->table('cache')->pluck('key')->all());
    }

    public function testUnknownGrammarCannotClearAPrefixedStore(): void
    {
        [$store, $table] = $this->getStore();
        $table->expects('delete')->never();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Use dedicated tables with an empty prefix.');

        $store->flush();
    }

    public function testItemsMayBeFlushedFromCache(): void
    {
        [$store, $table] = $this->getStore(prefix: '');
        $table->expects('delete')->returns(2);

        $result = $store->flush();
        $this->assertTrue($result);
    }

    public function testLocksMayBeFlushedFromCache(): void
    {
        [$store, , , $resolver] = $this->getStore(prefix: '', lockConnection: 'locks');
        $lockConnection = Double::for(Connection::class)->strict();
        $lockTable = Double::for(Builder::class)->strict();
        $resolver->allows('connection')->with('locks')->returns($lockConnection);
        $lockConnection->expects('table')->with('cache_locks')->returns($lockTable);
        $lockTable->expects('delete')->returns(2);

        $result = $store->flushLocks();
        $this->assertTrue($result);
    }

    public function testIncrementUnsetValue(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(100));

        [$store, $table, $connection] = $this->getStore();

        $connection->expects('transaction')->with(Argument::type(Closure::class))->resolves(fn (Closure $closure): mixed => $closure($connection));
        $table->expects('where')->with('key', 'prefixfoo')->returns($table);
        $table->expects('lockForUpdate')->returns($table);
        $table->expects('first')->returns(null);
        $table->expects('insertOrIgnore')->with(['key' => 'prefixfoo', 'value' => serialize(1), 'expiration' => 100 + 315360000])->returns(1);

        $this->assertSame(1, $store->increment('foo'));
    }

    public function testIncrementUnsetValueWithSimulatedRaceCondition(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(100));

        [$store, $table, $connection] = $this->getStore();
        $cache = new stdClass;

        $cache->value = serialize(1);
        $cache->expiration = 160;

        $connection->expects('transaction')->with(Argument::type(Closure::class))->times(2)->resolves(fn (Closure $closure): mixed => $closure($connection));
        $table->expects('where')->with('key', 'prefixfoo')->times(3)->returns($table);
        $table->expects('lockForUpdate')->times(2)->returns($table);
        $table->expects('first')->times(2)->returns(null, $cache);
        $table->expects('insertOrIgnore')->with(['key' => 'prefixfoo', 'value' => serialize(1), 'expiration' => 100 + 315360000])->returns(0);
        $table->expects('update')->with(['value' => serialize(2)])->returns(1);

        $this->assertSame(2, $store->increment('foo'));
    }

    public function testIncrementUnsetValueThatCannotBeAdded(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(100));

        [$store, $table, $connection] = $this->getStore();

        $connection->expects('transaction')->with(Argument::type(Closure::class))->times(2)->resolves(fn (Closure $closure): mixed => $closure($connection));
        $table->expects('where')->with('key', 'prefixfoo')->times(2)->returns($table);
        $table->expects('lockForUpdate')->times(2)->returns($table);
        $table->expects('first')->times(2)->returns(null);
        $table->expects('insertOrIgnore')->with(['key' => 'prefixfoo', 'value' => serialize(1), 'expiration' => 100 + 315360000])->times(2)->returns(0);

        $this->assertFalse($store->increment('foo'));
    }

    #[TestWith(['bar'])]
    #[TestWith([new CanceledDeserialization(false)])]
    #[TestWith(['01'])]
    #[TestWith([PHP_INT_MAX])]
    public function testIncrementRejectsInvalidValuesAndOverflow(mixed $value): void
    {
        [$store, $table, $connection] = $this->getStore();
        $cache = new stdClass;

        $cache->value = serialize($value);
        $cache->expiration = time() + 60;

        $connection->expects('transaction')->with(Argument::type(Closure::class))->resolves(fn (Closure $closure): mixed => $closure($connection));
        $table->expects('where')->with('key', 'prefixfoo')->returns($table);
        $table->expects('lockForUpdate')->returns($table);
        $table->expects('first')->returns($cache);

        $this->assertFalse($store->increment('foo'));
    }

    public function testIncrementExistingValue(): void
    {
        [$store, $table, $connection] = $this->getStore();
        $cache = new stdClass;

        $cache->value = serialize(2);
        $cache->expiration = time() + 60;

        $connection->expects('transaction')->with(Argument::type(Closure::class))->resolves(fn (Closure $closure): mixed => $closure($connection));
        $table->expects('where')->with('key', 'prefixfoo')->times(2)->returns($table);
        $table->expects('lockForUpdate')->returns($table);
        $table->expects('first')->returns($cache);
        $table->expects('update')->with(['value' => serialize(3)])->returns(1);

        $this->assertSame(3, $store->increment('foo'));
    }

    public function testIncrementExpiredValue(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('100.500000'));

        [$store, $table, $connection] = $this->getStore();
        $cache = new stdClass;

        $cache->value = serialize(5);
        $cache->expiration = 100;

        $connection->expects('transaction')->with(Argument::type(Closure::class))->resolves(fn (Closure $closure): mixed => $closure($connection));
        $table->expects('where')->with('key', 'prefixfoo')->times(2)->returns($table);
        $table->expects('lockForUpdate')->returns($table);
        $table->expects('first')->returns($cache);
        $table->expects('update')->with(['value' => serialize(1), 'expiration' => 101 + 315360000])->returns(1);

        $this->assertSame(1, $store->increment('foo'));
    }

    public function testNegativeIncrementOnMissingKey(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(100));

        [$store, $table, $connection] = $this->getStore();

        $connection->expects('transaction')->with(Argument::type(Closure::class))->resolves(fn (Closure $closure): mixed => $closure($connection));
        $table->expects('where')->with('key', 'prefixfoo')->returns($table);
        $table->expects('lockForUpdate')->returns($table);
        $table->expects('first')->returns(null);
        $table->expects('insertOrIgnore')->with(['key' => 'prefixfoo', 'value' => serialize(-1), 'expiration' => 100 + 315360000])->returns(1);

        $this->assertSame(-1, $store->increment('foo', -1));
    }

    public function testNegativeIncrementWithNonNumericValue(): void
    {
        [$store, $table, $connection] = $this->getStore();
        $cache = new stdClass;

        $cache->value = serialize('bar');
        $cache->expiration = time() + 60;

        $connection->expects('transaction')->with(Argument::type(Closure::class))->resolves(fn (Closure $closure): mixed => $closure($connection));
        $table->expects('where')->with('key', 'prefixfoo')->returns($table);
        $table->expects('lockForUpdate')->returns($table);
        $table->expects('first')->returns($cache);

        $this->assertFalse($store->increment('foo', -1));
    }

    #[TestWith([1, 2])]
    #[TestWith([3, 0])]
    public function testNegativeIncrementOnExistingValue(int $amount, int $expected): void
    {
        [$store, $table, $connection] = $this->getStore();
        $cache = new stdClass;

        $cache->value = serialize(3);
        $cache->expiration = time() + 60;

        $connection->expects('transaction')->with(Argument::type(Closure::class))->resolves(fn (Closure $closure): mixed => $closure($connection));
        $table->expects('where')->with('key', 'prefixbar')->times(2)->returns($table);
        $table->expects('lockForUpdate')->returns($table);
        $table->expects('first')->returns($cache);
        $table->expects('update')->with(['value' => serialize($expected)])->returns(1);

        $this->assertSame($expected, $store->increment('bar', -$amount));
    }

    public function testTouchExtendsTtl(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(0));

        $store = $this->getMockBuilder(DatabaseStore::class)->onlyMethods(['getTime'])->setConstructorArgs($this->getMocks())->getMock();
        [$table] = $this->mockTable($store);

        $store->expects($this->once())->method('getTime')->willReturn(0);
        $table->expects('where')->times(2)->returns($table);
        $table->expects('update')->with(['expiration' => 60])->returns(1);

        $this->assertTrue($store->touch('foo', 60));
    }

    public function testTouchExtendsTtlOnPostgres(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(0));

        $store = $this->getMockBuilder(DatabaseStore::class)->onlyMethods(['getTime'])->setConstructorArgs($this->getPostgresMocks())->getMock();
        [$table] = $this->mockTable($store);

        $store->expects($this->once())->method('getTime')->willReturn(0);
        $table->expects('where')->times(2)->returns($table);
        $table->expects('update')->with(['expiration' => 60])->returns(1);

        $this->assertTrue($store->touch('foo', 60));
    }

    public function testTouchExtendsTtlOnSqlite(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(0));

        $store = $this->getMockBuilder(DatabaseStore::class)->onlyMethods(['getTime'])->setConstructorArgs($this->getSqliteMocks())->getMock();
        [$table] = $this->mockTable($store);

        $store->expects($this->once())->method('getTime')->willReturn(0);
        $table->expects('where')->times(2)->returns($table);
        $table->expects('update')->with(['expiration' => 60])->returns(1);

        $this->assertTrue($store->touch('foo', 60));
    }

    public function testSupportsFlushingLocksRequiresSeparateLockTable(): void
    {
        [$store] = $this->getStore();

        $this->assertTrue($store->supportsFlushingLocks());

        $store = new DatabaseStore(Double::for(ConnectionResolverInterface::class)->strict(), 'default', 'cache', '', 'cache');

        $this->assertFalse($store->supportsFlushingLocks());
    }

    public function testPruneExpiredRemovesExpiredEntries(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        [$store, $table] = $this->getStore();
        $table->expects('identifiedBy')->with('key')->returns($table);
        $table->expects('where')->with('expiration', '<=', $now->getTimestamp())->returns($table);
        $table->expects('orderBy')->with('expiration')->returns($table);
        $table->expects('limit')->with(1000)->returns($table);
        $table->expects('delete')->times(2)->returns(1000, 5);

        $this->assertSame(1005, $store->pruneExpired());
    }

    public function testGetPrefixReturnsConfiguredPrefix(): void
    {
        [$store] = $this->getStore();
        $this->assertSame('prefix', $store->getPrefix());
    }

    /**
     * Get a DatabaseStore instance with mocked dependencies.
     */
    protected function getStore(
        array|bool|null $serializableClasses = null,
        ?SerializableClassPolicy $serializableClassPolicy = null,
        string $prefix = 'prefix',
        ?string $lockConnection = null,
    ): array {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $table = Double::for(Builder::class)->strict();
        $table->allows('useWritePdo');
        $table->allows('getGrammar')->returns(new Grammar($connection));

        $resolver->allows('connection')->with('default')->returns($connection);
        $connection->allows('table')->with('table')->returns($table);

        $store = new DatabaseStore(
            $resolver,
            'default',
            'table',
            $prefix,
            serializableClasses: $serializableClasses,
            serializableClassPolicy: $serializableClassPolicy,
            lockConnectionName: $lockConnection,
        );

        return [$store, $table, $connection, $resolver];
    }

    /**
     * Get a DatabaseStore instance with a mocked Postgres connection.
     */
    protected function getPostgresStore(): array
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(PostgresConnection::class)->strict();
        $table = Double::for(Builder::class)->strict();
        $table->allows('useWritePdo');
        $table->allows('getGrammar')->returns(new PostgresGrammar($connection));

        $resolver->allows('connection')->with('default')->returns($connection);
        $connection->allows('table')->with('table')->returns($table);

        $store = new DatabaseStore($resolver, 'default', 'table', 'prefix');

        return [$store, $table, $connection, $resolver];
    }

    /**
     * Get a DatabaseStore instance with a mocked SQLite connection.
     */
    protected function getSqliteStore(): array
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(SQLiteConnection::class)->strict();
        $table = Double::for(Builder::class)->strict();
        $table->allows('useWritePdo');
        $table->allows('getGrammar')->returns(new SQLiteGrammar($connection));

        $resolver->allows('connection')->with('default')->returns($connection);
        $connection->allows('table')->with('table')->returns($table);

        $store = new DatabaseStore($resolver, 'default', 'table', 'prefix');

        return [$store, $table, $connection, $resolver];
    }

    /**
     * Get mock arguments for creating a DatabaseStore.
     */
    protected function getMocks(): array
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->with('default')->returns(Double::for(Connection::class)->strict());

        return [$resolver, 'default', 'table', 'prefix'];
    }

    /**
     * Get mock arguments for creating a DatabaseStore with Postgres connection.
     */
    protected function getPostgresMocks(): array
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->with('default')->returns(Double::for(PostgresConnection::class)->strict());

        return [$resolver, 'default', 'table', 'prefix'];
    }

    /**
     * Get mock arguments for creating a DatabaseStore with SQLite connection.
     */
    protected function getSqliteMocks(): array
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->with('default')->returns(Double::for(SQLiteConnection::class)->strict());

        return [$resolver, 'default', 'table', 'prefix'];
    }

    /**
     * Set up a table mock on an already-created store.
     *
     * Used when the store is created via getMockBuilder (for stubbing methods like getTime)
     * where we can't use the getStore() helper. Gets the connection from the store's
     * resolver (which was set up by getMocks/getPostgresMocks/getSqliteMocks) and
     * configures the table mock.
     */
    protected function mockTable(DatabaseStore $store): array
    {
        $table = Double::for(Builder::class)->strict();
        $connection = $store->getConnection();
        $connection->allows('table')->with('table')->returns($table);

        return [$table];
    }
}
