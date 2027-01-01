<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use __PHP_Incomplete_Class;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\CacheLocksFlushed;
use Hypervel\Cache\MemoizedStore;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\SessionStore;
use Hypervel\Cache\SwooleStore;
use Hypervel\Cache\SwooleTableManager;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Contracts\Session\Session;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\QueryException;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Events\Dispatcher as Event;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\Concerns\InteractsWithSwooleTables;
use Hypervel\Redis\PhpRedisConnection;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Redis\Pool\RedisPool;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use ReflectionProperty;
use stdClass;

use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function Hypervel\Coroutine\parallel;

class CacheManagerTest extends TestCase
{
    use InteractsWithSwooleTables;
    use VerifiesDoubles;

    public function testCustomDriverClosureBoundObjectIsCacheManager(): void
    {
        $manager = new CacheManager($this->getApp([
            'cache' => [
                'stores' => [
                    __CLASS__ => [
                        'driver' => __CLASS__,
                    ],
                ],
            ],
        ]));
        $boundTo = null;
        $manager->extend(__CLASS__, function () use (&$boundTo): Repository {
            $boundTo = $this;

            return new Repository(new ArrayStore);
        });

        $manager->store(__CLASS__);

        $this->assertSame($manager, $boundTo);
    }

    public function testCustomDriverStaticClosure(): void
    {
        $manager = new CacheManager($this->getApp([
            'cache' => [
                'stores' => [
                    __CLASS__ => [
                        'driver' => __CLASS__,
                    ],
                ],
            ],
        ]));

        $driver = new Repository(new ArrayStore);

        $manager->extend(__CLASS__, static fn (): Repository => $driver);
        $this->assertSame($driver, $manager->store(__CLASS__));
    }

    public function testInvokableObjectDriverClosure(): void
    {
        $manager = new CacheManager($this->getApp([
            'cache' => [
                'stores' => [
                    __CLASS__ => [
                        'driver' => __CLASS__,
                    ],
                ],
            ],
        ]));

        $driver = new Repository(new ArrayStore);
        $creator = new CustomCacheDriver($driver);

        $manager->extend(__CLASS__, $creator(...));
        $this->assertSame($driver, $manager->store(__CLASS__));
    }

    public function testCustomDriverOverridesInternalDrivers(): void
    {
        $userConfig = [
            'cache' => [
                'stores' => [
                    'my_store' => [
                        'driver' => 'array',
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);
        $cacheManager = new CacheManager($app);

        $repository = Double::for(CacheRepository::class)->strict();
        $repository->allows('get')->with('foo')->returns('bar');

        $cacheManager->extend('array', fn (): CacheRepository => $repository);

        $driver = $cacheManager->store('my_store');

        $this->assertSame('bar', $driver->get('foo'));
    }

    public function testCoordinationSharesTheNamedStoreAcrossCoroutinesOnlyWithinOneApplication(): void
    {
        $config = ['cache' => [
            'default' => 'layered',
            'coordination_store' => 'test.signals',
            'stores' => [
                'layered' => ['driver' => 'stack', 'stores' => ['local']],
                'local' => ['driver' => 'array'],
                'test.signals' => ['driver' => 'worker-array'],
            ],
        ]];
        $cache = new CacheManager($this->getApp($config));
        $cache->coordinationStore()->put('paused', true, ttl: null);

        $this->assertSame([true], parallel([fn () => $cache->coordinationStore()->get('paused')]));
        $this->assertTrue($cache->store('test.signals')->get('paused'));
        $this->assertNull($cache->store()->get('paused'));
        $this->assertNull((new CacheManager($this->getApp($config)))->coordinationStore()->get('paused'));
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith([false])]
    public function testCoordinationRequiresAnExplicitStoreOnlyWhenUsed(string|false|null $name): void
    {
        $app = $this->getApp(['cache' => [
            'default' => 'shared',
            'coordination_store' => $name,
            'stores' => ['shared' => ['driver' => 'database', 'connection' => 'testing', 'table' => 'cache', 'prefix' => 'app:']],
        ]]);
        $app->instance('db', Double::for(ConnectionResolverInterface::class)->strict());
        $cache = new CacheManager($app);

        $this->assertSame('shared', $cache->store()->getName());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cache.coordination_store');
        $cache->coordinationStore();
    }

    #[TestWith(['missing', 'Cache store [missing] is not defined.'])]
    #[TestWith(['shared', 'Driver [Redis] is not supported. Use an exact cache driver name or register it with CacheManager::extend().'])]
    public function testCoordinationReportsStoreAndDriverTypos(string $name, string $message): void
    {
        $cache = new CacheManager($this->getApp(['cache' => [
            'coordination_store' => $name,
            'stores' => ['shared' => ['driver' => 'Redis']],
        ]]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);
        $cache->coordinationStore();
    }

    #[TestWith(['array'])]
    #[TestWith(['session'])]
    #[TestWith(['swoole'])]
    #[TestWith(['stack'])]
    #[TestWith(['null'])]
    public function testCoordinationRejectsAnUnsuitableStore(string $driver): void
    {
        $cache = new CacheManager($this->getApp(['cache' => [
            'coordination_store' => 'local',
            'stores' => ['local' => ['driver' => $driver]],
        ]]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cache.coordination_store');
        $cache->coordinationStore();
    }

    public function testCoordinationChecksTheActualStoreWhenACustomCreatorOverridesABuiltInDriver(): void
    {
        $cache = new CacheManager($this->getApp(['cache' => [
            'coordination_store' => 'shared',
            'stores' => ['shared' => ['driver' => 'redis']],
        ]]));
        $cache->extend('redis', static fn () => new Repository(new ArrayStore));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cache.coordination_store');
        $cache->coordinationStore();
    }

    public function testItCanBuildRepositories(): void
    {
        $app = $this->getApp([]);
        $cacheManager = new CacheManager($app);

        $arrayCache = $cacheManager->build(['driver' => 'array']);
        $nullCache = $cacheManager->build(['driver' => 'null']);

        $this->assertInstanceOf(ArrayStore::class, $arrayCache->getStore());
        $this->assertInstanceOf(NullStore::class, $nullCache->getStore());
    }

    public function testCustomRepositoriesReceiveTheirConfiguredNameWithoutReplacingAnExplicitName(): void
    {
        $manager = new CacheManager($this->getApp([
            'cache' => ['stores' => [
                'custom' => ['driver' => 'custom'],
                'wrapped' => ['driver' => 'custom', 'store' => 'backing'],
                'alias' => ['driver' => 'named'],
            ]],
        ]));
        $manager->extend('custom', fn (): Repository => $manager->repository(new WorkerArrayStore));
        $named = new Repository(new WorkerArrayStore, ['store' => 'original']);
        $manager->extend('named', static fn (): Repository => $named);

        $this->assertSame('custom', $manager->store('custom')->getName());
        $this->assertSame('wrapped', $manager->store('wrapped')->getName());
        $this->assertSame($named, $manager->store('alias'));
        $this->assertSame('original', $named->getName());
        $this->assertNull($manager->repository(new WorkerArrayStore)->getName());
    }

    #[DataProvider('circularStores')]
    public function testRejectsCircularStoreDefinitions(array $stores, string $cycle): void
    {
        $manager = new CacheManager($this->getApp(['cache' => ['stores' => $stores]]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Circular cache store definition detected: ' . $cycle . '.');

        $manager->store('main');
    }

    /**
     * Provide recursive built-in store definitions.
     */
    public static function circularStores(): array
    {
        return [
            'self stack' => [[
                'main' => ['driver' => 'stack', 'stores' => ['main']],
            ], 'main -> main'],
            'nested cycle' => [[
                'main' => ['driver' => 'stack', 'stores' => ['first']],
                'first' => ['driver' => 'stack', 'stores' => ['second']],
                'second' => ['driver' => 'stack', 'stores' => ['first' => ['ttl' => 60]]],
            ], 'first -> second -> first'],
        ];
    }

    #[DataProvider('acyclicStores')]
    public function testNestedAndSharedStoresRemainUsable(array $stores): void
    {
        $app = $this->getApp(['cache' => ['stores' => $stores]]);
        $app->instance(Dispatcher::class, new Event);
        $manager = new CacheManager($app);
        $repository = $manager->store('main');

        $this->assertTrue($repository->tryPut('key', 'value', 60));
        $this->assertSame('value', $repository->get('key'));
    }

    /**
     * Provide valid nested and shared store definitions.
     */
    public static function acyclicStores(): array
    {
        return [
            'nested' => [[
                'main' => ['driver' => 'stack', 'stores' => ['nested']],
                'nested' => ['driver' => 'stack', 'stores' => ['leaf' => ['ttl' => 60]]],
                'leaf' => ['driver' => 'array'],
            ]],
            'shared child' => [[
                'main' => ['driver' => 'stack', 'stores' => ['first', 'second']],
                'first' => ['driver' => 'stack', 'stores' => ['leaf']],
                'second' => ['driver' => 'stack', 'stores' => ['leaf']],
                'leaf' => ['driver' => 'array'],
            ]],
        ];
    }

    public function testOnDemandWrapperNameCanMatchItsChild(): void
    {
        $manager = new CacheManager($this->getApp(['cache' => ['stores' => [
            'array' => ['driver' => 'array'],
        ]]]));
        $repository = $manager->build(['driver' => 'stack', 'name' => 'array', 'stores' => ['array']]);

        $this->assertTrue($repository->tryPut('key', 'value', 60));
        $this->assertSame('value', $repository->get('key'));
    }

    #[TestWith(['Stack'])]
    #[TestWith(['Database'])]
    #[TestWith(['worker_array'])]
    public function testBuiltInDriversRequireTheirExactName(string $driver): void
    {
        $manager = new CacheManager($this->getApp([]));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Driver [{$driver}] is not supported.");
        $manager->build(['driver' => $driver]);
    }

    public function testWrapperValidationRespectsCustomCreators(): void
    {
        $manager = new CacheManager($this->getApp(['cache' => ['default' => 'main', 'stores' => [
            'main' => ['driver' => 'stack', 'stores' => ['custom']],
            'custom' => ['driver' => 'Stack', 'stores' => ['custom']],
        ]]]));
        $manager->extend('Stack', fn (): Repository => new Repository(new ArrayStore));

        $this->assertSame(['main'], $manager->getStoreNamesForDriver('stack'));
        $repository = $manager->store('main');

        $this->assertTrue($repository->tryPut('key', 'value', 60));
        $this->assertSame('value', $repository->get('key'));
    }

    public function testGetStoreNamesForDriverTraversesNestedStacksIncludingCustomDrivers(): void
    {
        $manager = new CacheManager($this->getApp(['cache' => ['default' => 'mixed_stack', 'coordination_store' => 'db', 'pruning' => ['database' => ['stores' => null]], 'stores' => [
            'array' => ['driver' => 'array'],
            'db' => ['driver' => 'database'],
            'nested_db' => ['driver' => 'database'],
            'custom_db' => ['driver' => 'Database'],
            'tenant' => ['driver' => 'tenant', 'store' => 'array'],
            'tenant_wrong_case' => ['driver' => 'Tenant', 'store' => 'array'],
            'layered' => ['driver' => 'stack', 'stores' => ['array', 'inner']],
            'inner' => ['driver' => 'stack', 'stores' => ['tenant', 'array']],
            'mixed_stack' => ['driver' => 'stack', 'stores' => ['nested' => ['ttl' => 60], 'custom_db', 'db']],
            'nested' => ['driver' => 'stack', 'stores' => ['tenant', 'tenant_wrong_case', 'array', 'nested_db']],
            'shadowed' => ['driver' => 'st_ack', 'stores' => ['tenant']],
        ]]]));
        $this->assertSame(['nested_db', 'db'], $manager->pruningStoreNames('database'));
        $manager->extend('database', fn (): Repository => new Repository(new ArrayStore));
        $this->assertSame([], $manager->pruningStoreNames('database'));
        $manager->extend('Database', fn (): Repository => new Repository(new ArrayStore));
        $manager->extend('tenant', fn (): Repository => new Repository(new ArrayStore));
        $manager->extend('st_ack', fn (): Repository => new Repository(new ArrayStore));

        $this->assertSame(['tenant'], $manager->getStoreNamesForDriver('tenant', 'layered'));
        $this->assertSame(['tenant'], $manager->getStoreNamesForDriver('tenant', 'inner'));
        $this->assertSame(['tenant'], $manager->getStoreNamesForDriver('tenant', 'mixed_stack'));
        $this->assertSame(['tenant'], $manager->getStoreNamesForDriver('tenant', 'nested'));
        $this->assertSame([], $manager->getStoreNamesForDriver('tenant', 'shadowed'));
        $this->assertSame(['nested_db', 'db'], $manager->getStoreNamesForDriver('database'));
        $this->assertSame([], $manager->getStoreNamesForDriver('tenant', 'array'));
    }

    public function testManagerBuiltSerializingStoresShareOnePolicy(): void
    {
        $app = $this->getAppWithRedis([
            'cache' => [
                'prefix' => 'cache:',
                'serializable_classes' => false,
                'stores' => [
                    'array' => ['driver' => 'array', 'serialize' => true],
                    'worker' => ['driver' => 'worker-array', 'serialize' => true],
                    'database' => ['driver' => 'database', 'connection' => 'testing', 'table' => 'cache'],
                    'file' => ['driver' => 'file', 'path' => __DIR__],
                    'redis' => ['driver' => 'redis', 'connection' => 'default'],
                    'swoole' => ['driver' => 'swoole', 'table' => 'default'],
                ],
                'swoole_tables' => [
                    'default' => [
                        'rows' => 128,
                        'bytes' => 10240,
                        'conflict_proportion' => 0.2,
                    ],
                ],
            ],
        ]);
        $app->instance('db', Double::for(ConnectionResolverInterface::class)->strict());
        $app->instance('files', new Filesystem);
        $app->instance(SwooleTableManager::class, new SwooleTableManager($app));
        $manager = new CacheManager($app);
        $policies = [];

        foreach (['array', 'worker', 'database', 'file', 'redis', 'swoole'] as $name) {
            $store = $manager->store($name)->getStore();
            $property = new ReflectionProperty($store, 'serializableClassPolicy');
            $policies[] = $property->getValue($store);

            if ($name !== 'swoole') {
                $classesProperty = new ReflectionProperty($store, 'serializableClasses');

                $this->assertNull($classesProperty->getValue($store));
            }
        }

        $this->trackSwooleTable($app->make(SwooleTableManager::class)->get('default')->table());

        foreach ($policies as $policy) {
            $this->assertSame($policies[0], $policy);
        }
    }

    public function testStoreConstructedBeforeDeclarationSeesUpdatedPolicy(): void
    {
        $manager = new CacheManager($this->getApp([
            'cache' => [
                'serializable_classes' => false,
                'stores' => [
                    'array' => ['driver' => 'array', 'serialize' => true],
                ],
            ],
        ]));
        $store = $manager->store('array');
        $store->put('object', new stdClass, 60);

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $store->get('object'));

        $manager->allowSerializableClassesUsing(static fn (): array => [stdClass::class]);

        $this->assertInstanceOf(stdClass::class, $store->get('object'));
    }

    public function testOnDemandBuildSeesLaterDeclarations(): void
    {
        $manager = new CacheManager($this->getApp([
            'cache' => ['serializable_classes' => false],
        ]));
        $store = $manager->build(['driver' => 'array', 'serialize' => true]);
        $store->put('object', new stdClass, 60);

        $manager->allowSerializableClassesUsing(static fn (): array => [stdClass::class]);

        $this->assertInstanceOf(stdClass::class, $store->get('object'));
    }

    public function testConfiguredPolicyReadsCurrentApplicationBeforeFinalization(): void
    {
        $manager = new CacheManager($this->getApp([
            'cache' => ['serializable_classes' => false],
        ]));
        $store = $manager->build(['driver' => 'array', 'serialize' => true]);
        $store->put('object', new stdClass, 60);

        $manager->setApplication($this->getApp([
            'cache' => ['serializable_classes' => true],
        ]));
        $manager->finalizeSerializableClasses();

        $this->assertInstanceOf(stdClass::class, $store->get('object'));
    }

    public function testItCanBuildWorkerArrayRepositories(): void
    {
        $app = $this->getApp([]);
        $cacheManager = new CacheManager($app);

        $repository = $cacheManager->build(['driver' => 'worker-array']);

        $this->assertInstanceOf(WorkerArrayStore::class, $repository->getStore());
    }

    public function testSwooleDriverUsesConfiguredSerializableClasses(): void
    {
        $app = $this->getApp([
            'cache' => [
                'serializable_classes' => false,
                'stores' => [
                    'swoole' => [
                        'driver' => 'swoole',
                        'table' => 'default',
                    ],
                ],
                'swoole_tables' => [
                    'default' => [
                        'rows' => 128,
                        'bytes' => 10240,
                        'conflict_proportion' => 0.2,
                    ],
                ],
            ],
        ]);
        $app->instance(SwooleTableManager::class, new SwooleTableManager($app));

        $store = (new CacheManager($app))->store('swoole')->getStore();
        $this->trackSwooleTable($app->make(SwooleTableManager::class)->get('default')->table());

        $this->assertInstanceOf(SwooleStore::class, $store);
        $this->assertTrue($store->put('foo', new stdClass, 60));
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $store->get('foo'));
    }

    public function testResolvingASwooleStoreRejectsAnUnsupportedEvictionPolicy(): void
    {
        $app = $this->getApp(['cache' => [
            'stores' => ['local' => ['driver' => 'swoole', 'table' => 'small', 'eviction_policy' => 'lfu']],
            'swoole_tables' => ['small' => ['rows' => 32, 'bytes' => 256]],
        ]]);
        $app->instance(SwooleTableManager::class, new SwooleTableManager($app));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported Swoole eviction policy [lfu]. Use lru or noeviction.');
        (new CacheManager($app))->store('local');
    }

    public function testResolvingSwooleStoresLeavesTheirTableUnallocatedUntilUse(): void
    {
        $app = $this->getApp(['cache' => [
            'stores' => [
                'local' => ['driver' => 'swoole', 'table' => 'small'],
                'stack' => ['driver' => 'stack', 'stores' => ['local']],
                'undefined' => ['driver' => 'swoole', 'table' => 'missing'],
            ],
            'swoole_tables' => ['small' => ['rows' => 32, 'bytes' => 256]],
        ]]);
        $tables = new SwooleTableManager($app);
        $app->instance(SwooleTableManager::class, $tables);
        $cache = new CacheManager($app);
        $direct = $cache->store('local');
        $stack = $cache->store('stack');
        $states = new ReflectionProperty($tables, 'states');

        $this->assertInstanceOf(SwooleStore::class, $direct->getStore());
        $this->assertSame([], $states->getValue($tables));

        $stack->put('key', 'value', 3);
        $this->trackSwooleTable($tables->get('small')->table());
        $this->assertSame('value', $stack->get('key'));
        $this->assertSame(['small'], array_keys($states->getValue($tables)));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Swoole table [missing] is not defined.');
        $cache->store('undefined');
    }

    public function testWorkerArrayResolvesByItsExactDriverName(): void
    {
        $userConfig = [
            'cache' => [
                'stores' => [
                    'worker' => [
                        'driver' => 'worker-array',
                    ],
                ],
            ],
        ];

        $cacheManager = new CacheManager($this->getApp($userConfig));

        $this->assertInstanceOf(WorkerArrayStore::class, $cacheManager->store('worker')->getStore());
    }

    public function testCustomCreatorsStillOverrideMultiWordInternalDrivers(): void
    {
        $userConfig = [
            'cache' => [
                'stores' => [
                    'worker' => [
                        'driver' => 'worker-array',
                    ],
                ],
            ],
        ];

        $cacheManager = new CacheManager($this->getApp($userConfig));
        $repository = Double::for(CacheRepository::class)->strict();

        $cacheManager->extend('worker-array', fn (): CacheRepository => $repository);

        $this->assertSame($repository, $cacheManager->store('worker'));
    }

    public function testItMakesRepositoryWhenContainerHasNoDispatcher(): void
    {
        $userConfig = [
            'cache' => [
                'stores' => [
                    'my_store' => [
                        'driver' => 'array',
                        'events' => true,
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);
        $this->assertFalse($app->bound(Dispatcher::class));

        $cacheManager = new CacheManager($app);
        $repo = $cacheManager->repository($theStore = new NullStore, ['events' => true]);

        $this->assertNull($repo->getEventDispatcher());
        $this->assertSame($theStore, $repo->getStore());

        // binding dispatcher after the repo's birth will have no effect.
        $eventDispatcher = Double::for(Dispatcher::class)->strict();
        $app->instance(Dispatcher::class, $eventDispatcher);

        $this->assertNull($repo->getEventDispatcher());
        $this->assertSame($theStore, $repo->getStore());

        $cacheManager = new CacheManager($app);
        $repo = $cacheManager->repository(new NullStore, ['events' => true]);
        // now that the $app has a Dispatcher, the newly born repository will also have one.
        $this->assertSame($eventDispatcher, $repo->getEventDispatcher());
    }

    public function testItRefreshesDispatcherOnAllStores(): void
    {
        $userConfig = [
            'cache' => [
                'stores' => [
                    'store_1' => [
                        'driver' => 'array',
                        'events' => true,
                    ],
                    'store_2' => [
                        'driver' => 'array',
                        'events' => true,
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);

        $originalDispatcher = Double::for(Dispatcher::class)->strict();
        $app->instance(Dispatcher::class, $originalDispatcher);

        $cacheManager = new CacheManager($app);
        $repo1 = $cacheManager->store('store_1');
        $repo2 = $cacheManager->store('store_2');

        $this->assertSame($originalDispatcher, $repo1->getEventDispatcher());
        $this->assertSame($originalDispatcher, $repo2->getEventDispatcher());

        $replacementDispatcher = Double::for(Dispatcher::class)->strict();
        $app->instance(Dispatcher::class, $replacementDispatcher);

        $cacheManager->refreshEventDispatcher();

        $this->assertNotSame($repo1, $repo2);
        $this->assertSame($replacementDispatcher, $repo1->getEventDispatcher());
        $this->assertSame($replacementDispatcher, $repo2->getEventDispatcher());
    }

    public function testRefreshEventDispatcherSkipsCustomRepositoryImplementations(): void
    {
        $app = $this->getApp([
            'cache' => [
                'stores' => [
                    'custom' => ['driver' => 'custom'],
                ],
            ],
        ]);
        $app->instance(Dispatcher::class, Double::for(Dispatcher::class)->strict());

        $cacheManager = new CacheManager($app);
        $repository = Double::for(CacheRepository::class)->strict();
        $cacheManager->extend('custom', fn (): CacheRepository => $repository);

        $this->assertSame($repository, $cacheManager->store('custom'));

        $cacheManager->refreshEventDispatcher();

        $this->assertSame($repository, $cacheManager->store('custom'));
        $repository->unused();
    }

    public function testEachStoreReusesItsOwnRepository(): void
    {
        $manager = new CacheManager($this->getApp(['cache' => [
            'default' => 'first',
            'stores' => [
                'first' => ['driver' => 'array'],
                'second' => ['driver' => 'array'],
            ],
        ]]));

        $first = $manager->store();
        $second = $manager->store('second');

        $this->assertSame($first, $manager->store('first'));
        $this->assertSame($second, $manager->store('second'));
        $this->assertNotSame($first, $second);
    }

    public function testMemoizedRepositoriesBelongToTheirManager(): void
    {
        $config = ['cache' => ['stores' => ['array' => ['driver' => 'array']]]];
        $first = new CacheManager($this->getApp($config));
        $second = new CacheManager($this->getApp($config));

        $first->memo('array')->put('key', 'first', 60);
        $second->memo('array')->put('key', 'second', 60);
        $firstMemo = $first->memo('array');

        $this->assertSame('first', $firstMemo->get('key'));
        $this->assertSame('second', $second->memo('array')->get('key'));

        $this->assertInstanceOf(MemoizedStore::class, $firstMemo->getStore());
        $this->assertSame($first->store('array')->getStore(), $firstMemo->getStore()->getInnerStore());
        $this->assertSame($firstMemo, $first->memo('array'));
    }

    public function testMemoizedRepositoriesPreserveStoreIdentityAndSuppressDuplicateEvents(): void
    {
        $app = $this->getApp(['cache' => ['stores' => ['named' => ['driver' => 'worker-array']]]]);
        $events = new Event($app);
        $app->instance(Dispatcher::class, $events);
        $manager = new CacheManager($app);
        $eventsSeen = [];
        $events->listen('Hypervel\Cache\Events\*', static function (string $event, array $payload) use (&$eventsSeen): void {
            $eventsSeen[] = $payload[0]->storeName;
        });
        $memo = $manager->memo('named');

        $this->assertSame('named', $memo->getName());
        $this->assertNull($memo->getEventDispatcher());
        $memo->put('key', 'value', 60, tags: ['orders']);
        $memo->get('key');
        $afterFirstRead = count($eventsSeen);
        $memo->get('key');

        $this->assertNotEmpty($eventsSeen);
        $this->assertSame(['named'], array_values(array_unique($eventsSeen)));
        $this->assertCount($afterFirstRead, $eventsSeen);
    }

    public function testMemoizedLockFlushDispatchesOnceForTheBackingStore(): void
    {
        $app = $this->getApp(['cache' => ['stores' => [
            'primary' => ['driver' => 'array'],
        ]]]);
        $events = new Event($app);
        $app->instance(Dispatcher::class, $events);
        $flushed = [];
        $events->listen(CacheLocksFlushed::class, static function (CacheLocksFlushed $event) use (&$flushed): void {
            $flushed[] = $event->storeName;
        });

        (new CacheManager($app))->memo('primary')->flushLocks();
        $this->assertSame(['primary'], $flushed);
    }

    #[DataProvider('unsupportedDrivers')]
    public function testThrowExceptionWhenUnknownDriverIsUsed(string $driver, string $message): void
    {
        $this->expectExceptionObject(new InvalidArgumentException($message));

        $userConfig = [
            'cache' => [
                'stores' => [
                    'my_store' => [
                        'driver' => $driver,
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);

        $cacheManager = new CacheManager($app);

        $cacheManager->store('my_store');
    }

    public static function unsupportedDrivers(): iterable
    {
        yield ['Swoole', 'Driver [Swoole] is not supported.'];
        yield ['worker_array', 'Driver [worker_array] is not supported.'];
        yield ['unknown_taxi_driver', 'Driver [unknown_taxi_driver] is not supported.'];
        yield ['storage', 'Cache driver [storage] is not supported. Use the file driver for local caching or the filesystem API for disk storage.'];
        yield ['failover', 'Cache driver [failover] is not supported. Use a single store and configure failover on its backend.'];
    }

    public function testThrowExceptionWhenUnknownStoreIsUsed(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Cache store [alien_store] is not defined.'));

        $userConfig = [
            'cache' => [
                'stores' => [
                    'my_store' => [
                        'driver' => 'array',
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);

        $cacheManager = new CacheManager($app);

        $cacheManager->store('alien_store');
    }

    public function testDatabaseCacheKeepsZeroAsTheLockConnectionAndUsesTheConfiguredDefault(): void
    {
        $app = $this->getApp(['cache' => [
            'prefix' => '',
            'stores' => ['db' => ['driver' => 'database', 'table' => 'cache', 'lock_connection' => '0']],
        ]]);
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $app->make('config')->set('database.default', 'data');
        $resolver->expects('connection')->with('data')->returns($data = Double::for(Connection::class)->strict());
        $resolver->expects('connection')->with('0')->returns($locks = Double::for(Connection::class)->strict());
        $app->instance('db', $resolver);

        $store = (new CacheManager($app))->store('db')->getStore();
        $this->assertSame($locks, $store->getLockConnection());
        $this->assertSame($data, $store->getConnection());

        $app->make('config')->set('database.default', 'data::read');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('data::read');
        (new CacheManager($app))->store('db');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReplicaReadsRequireAnAvailableReadEndpoint(bool $writerOnly): void
    {
        $app = $this->getApp(['cache' => [
            'prefix' => '',
            'stores' => ['catalog' => ['driver' => 'database', 'table' => 'cache']],
        ]]);
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');
        if ($writerOnly) {
            $connection->setReadPdo(new PDO('sqlite::memory:'));
            $connection->useWriteConnectionExclusively();
        }

        $name = $writerOnly ? 'catalog::write' : 'catalog';
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $app->make('config')->set('database.default', $name);
        $resolver->expects('connection')->with($name)->returns($connection);
        $app->instance('db', $resolver);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('read endpoint');
        (new CacheManager($app))->replicaReader('catalog')->get('item');
    }

    public function testReplicaReadsLeaveRoutingAndExpiredRecordsAlone(): void
    {
        $app = $this->getApp(['cache' => [
            'prefix' => '',
            'serializable_classes' => false,
            'stores' => ['catalog' => ['driver' => 'database', 'table' => 'cache', 'connection' => 'split']],
        ]]);
        $writer = new PDO('sqlite::memory:');
        $reader = new PDO('sqlite::memory:');
        foreach ([$writer, $reader] as $database) {
            $database->exec('create table cache (key text primary key, value text, expiration integer)');
        }
        $reader->exec("insert into cache values ('item', 'i:1;', 4102444800), ('old', 'i:3;', 1)");
        $connection = new SQLiteConnection($writer, ':memory:', config: ['sticky' => true]);
        $connection->setReadPdo($reader)->setReadPdoConfig(['database' => ':memory:']);
        $connection->setReconnector(static fn (SQLiteConnection $connection) => $connection->setPdo($writer)->setReadPdo($reader));
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->with('split')->returns($connection);
        $app->instance('db', $resolver);
        $app->instance(Dispatcher::class, new Event($app));
        $manager = new CacheManager($app);
        $cache = $manager->store('catalog');
        $replica = $manager->replicaReader('catalog');
        $cache->putMany(['item' => 2, 'new' => 4], null);

        $this->assertSame(['item' => 1, 'new' => -1, 'old' => -1], $replica->getMany(['item', 'new', 'old'], -1));
        $this->assertSame(2, $reader->query('select count(*) from cache')->fetchColumn());
        $this->assertSame(['item' => 2, 'new' => 4], $cache->getMany(['item', 'new']));
        $this->assertSame($writer, $connection->getReadPdo());
        $this->assertSame(2, $connection->transaction(fn () => $replica->get('item')));

        $connection->disconnect();
        $this->assertSame(1, $replica->get('item'));
        $this->assertSame(2, $cache->get('item'));

        $app->instance(Dispatcher::class, $events = new Event($app));
        $manager->refreshEventDispatcher();
        $hits = [];
        $events->listen(CacheHit::class, static function (CacheHit $hit) use (&$hits): void {
            $hits[$hit->key] = $hit->value;
        });
        $connection->forgetRecordModificationState();
        $connection->usingWritePdo(function () use ($replica, $connection, $reader, $writer): void {
            $this->assertSame(1, $replica->get('item'));
            $this->assertSame($writer, $connection->getReadPdo());

            $reader->exec('drop table cache');
            try {
                $replica->get('item');
                $this->fail('A failed replica read must not fall back to the writer.');
            } catch (QueryException) {
                $this->assertSame($writer, $connection->getReadPdo());
            }
        });
        $this->assertSame(['item' => 1], $hits);
        $this->assertSame($reader, $connection->getReadPdo());

        $connection->setReadPdo(null);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('read endpoint');
        $replica->get('item');
    }

    public function testRedisOnlyIndexesTagsWhenEnabled(): void
    {
        $manager = new CacheManager($this->getAppWithRedis(['cache' => [
            'prefix' => 'test',
            'stores' => [
                'plain' => ['driver' => 'redis'],
                'indexed' => ['driver' => 'redis', 'tags' => true],
            ],
        ]]));

        $this->assertFalse($manager->store('plain')->supportsTags());
        $this->assertTrue($manager->store('indexed')->supportsTags());
    }

    #[TestWith(['connection'])]
    #[TestWith(['lock_connection'])]
    public function testEmptyRedisConnectionCannotRedirectCacheOrLockOperations(string $setting): void
    {
        $cache = new CacheManager($this->getAppWithRedis([
            'cache' => [
                'prefix' => 'app:',
                'stores' => ['redis' => ['driver' => 'redis', $setting => '']],
            ],
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Redis connection names cannot be empty');
        $cache->store('redis');
    }

    #[TestWith([['tag_mode' => 'any'], 'Replace tag_mode with tags'])]
    #[TestWith([['tag_mode' => 'all'], 'Replace tag_mode with tags'])]
    #[TestWith([['tags' => 'false'], 'tags setting must be a boolean'])]
    #[TestWith([['tags' => null], 'tags setting must be a boolean'])]
    public function testRedisDriverRejectsAmbiguousTagSettings(array $settings, string $message): void
    {
        $manager = new CacheManager($this->getAppWithRedis(['cache' => [
            'prefix' => 'test',
            'stores' => ['redis' => ['driver' => 'redis', ...$settings]],
        ]]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);
        $manager->store('redis');
    }

    public function testSessionDriverResolvesSessionStore(): void
    {
        $userConfig = [
            'cache' => [
                'stores' => [
                    'session' => [
                        'driver' => 'session',
                        'key' => '_test_cache',
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);

        $session = Double::for(Session::class)->strict();
        $app->instance('session.store', $session);

        $cacheManager = new CacheManager($app);

        $repository = $cacheManager->store('session');
        $store = $repository->getStore();

        $this->assertInstanceOf(SessionStore::class, $store);
    }

    public function testSessionDriverThrowsWhenSessionNotAvailable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Session store requires session manager to be available in container.');

        $userConfig = [
            'cache' => [
                'stores' => [
                    'session' => [
                        'driver' => 'session',
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);

        $cacheManager = new CacheManager($app);
        $cacheManager->store('session');
    }

    public function testNullDriverPreservesNamesAndEventSettings(): void
    {
        $config = ['driver' => 'null', 'events' => false];
        $app = $this->getApp(['cache' => ['stores' => ['null' => $config]]]);
        $app->instance(Dispatcher::class, new Event);
        $manager = new CacheManager($app);

        $this->assertNull($manager->store('null')->getEventDispatcher());
        $this->assertSame('discard', $manager->build($config + ['name' => 'discard'])->getName());
        $this->assertSame('ondemand', $manager->build($config)->getName());
    }

    public function testMakesRepositoryWithoutDispatcherWhenEventsDisabled(): void
    {
        $userConfig = [
            'cache' => [
                'stores' => [
                    'my_store' => [
                        'driver' => 'array',
                    ],
                    'my_store_without_events' => [
                        'driver' => 'array',
                        'events' => false,
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);
        $originalDispatcher = new Event;
        $app->instance(Dispatcher::class, $originalDispatcher);

        $cacheManager = new CacheManager($app);

        // The repository will have an event dispatcher
        $repo = $cacheManager->store('my_store');
        $this->assertSame($originalDispatcher, $repo->getEventDispatcher());

        $disabled = $cacheManager->build(['driver' => 'null', 'events' => false, 'name' => 'disabled']);
        $this->assertInstanceOf(Repository::class, $disabled);
        $this->assertSame('disabled', $disabled->getName());
        $this->assertNull($disabled->getEventDispatcher());

        $repoWithoutEvents = $cacheManager->store('my_store_without_events');
        $this->assertNull($repoWithoutEvents->getEventDispatcher());

        $replacementDispatcher = new Event;
        $app->instance(Dispatcher::class, $replacementDispatcher);

        $cacheManager->refreshEventDispatcher();

        $this->assertSame($replacementDispatcher, $repo->getEventDispatcher());
        $this->assertNull($repoWithoutEvents->getEventDispatcher());
    }

    public function testEnumStoreCanBeResolved(): void
    {
        $app = $this->getApp([
            'cache' => [
                'stores' => [
                    'array' => ['driver' => 'array'],
                ],
            ],
        ]);
        $cacheManager = new CacheManager($app);

        $store = $cacheManager->store(CacheStoreName::ArrayStore);

        $this->assertInstanceOf(ArrayStore::class, $store->getStore());
        $this->assertSame($store, $cacheManager->store(CacheStoreName::ArrayStore));
    }

    public function testZeroStoreNameCanBeResolvedFromEnumAndString(): void
    {
        $app = $this->getApp([
            'cache' => [
                'default' => 'array',
                'stores' => [
                    '0' => ['driver' => 'array'],
                    'array' => ['driver' => 'array'],
                    'layered' => ['driver' => 'stack', 'stores' => ['0' => ['ttl' => 60]]],
                ],
            ],
        ]);
        $cacheManager = new CacheManager($app);

        $store = $cacheManager->store(NumericCacheStoreName::Zero);

        $this->assertInstanceOf(ArrayStore::class, $store->getStore());
        $this->assertSame($store, $cacheManager->store('0'));
        $this->assertNotSame($store, $cacheManager->store());
        $this->assertSame(['0'], $cacheManager->getStoreNamesForDriver('array', 'layered'));
        $cacheManager->store('layered')->put('key', 'value', 60);
        $this->assertTrue($store->has('key'));
    }

    #[TestWith(['store'])]
    #[TestWith(['memo'])]
    public function testEmptyStoreNamesAreInvalid(string $method): void
    {
        $cacheManager = new CacheManager($this->getApp([
            'cache' => [
                'default' => 'array',
                'stores' => [
                    'array' => ['driver' => 'array'],
                ],
            ],
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Cache store names cannot be empty');

        $cacheManager->{$method}('');
    }

    public function testEnumDriverCanBeResolved(): void
    {
        $app = $this->getApp([
            'cache' => [
                'stores' => [
                    'array' => ['driver' => 'array'],
                ],
            ],
        ]);
        $cacheManager = new CacheManager($app);

        $store = $cacheManager->store(CacheStoreName::ArrayStore);

        $this->assertInstanceOf(ArrayStore::class, $store->getStore());
    }

    public function testEnumMemoStoreCanBeResolved(): void
    {
        $app = $this->getApp([
            'cache' => [
                'stores' => [
                    'array' => ['driver' => 'array'],
                ],
            ],
        ]);
        $cacheManager = new CacheManager($app);

        $store = $cacheManager->memo(CacheStoreName::ArrayStore);

        $this->assertSame($store, $cacheManager->memo(CacheStoreName::ArrayStore));
    }

    public function testEmptyDefaultNamesTheInvalidSetting(): void
    {
        $cacheManager = new CacheManager($this->getApp(['cache' => ['default' => '']]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cache.default');
        $cacheManager->store();
    }

    /**
     * Create a container with the given cache configuration.
     */
    protected function getApp(array $userConfig): Container
    {
        $app = new Container;
        $config = new ConfigRepository($userConfig);
        $app->instance('config', $config);

        return $app;
    }

    /**
     * Create a container with Redis collaborators.
     */
    protected function getAppWithRedis(array $userConfig): Container
    {
        $app = $this->getApp($userConfig);

        // Mock Redis client
        $redisClient = Double::for(Redis::class)->strict();
        $redisClient->allows('getOption')
            ->with(Redis::OPT_COMPRESSION)
            ->returns(Redis::COMPRESSION_NONE);
        $redisClient->allows('getOption')
            ->with(Redis::OPT_PREFIX)
            ->returns('');

        // Mock RedisConnection
        $connection = Double::for(PhpRedisConnection::class)->strict();
        $connection->allows('release');
        $connection->allows('serialized')->returns(false);
        $connection->allows('client')->returns($redisClient);

        // Mock RedisPool
        $pool = Double::for(RedisPool::class)->strict();
        $pool->allows('borrow')->returns($connection);

        $poolManager = Double::for(PoolManager::class)->strict();
        $poolManager->allows('pool')->with('default')->returns($pool);

        // Mock RedisFactory
        $redisFactory = Double::for(RedisFactory::class)->strict();

        $app->instance('redis', $redisFactory);
        $app->instance(PoolManager::class, $poolManager);

        Container::setInstance($app);

        return $app;
    }
}

class CustomCacheDriver
{
    /**
     * Create a custom cache driver factory.
     */
    public function __construct(private CacheRepository $driver)
    {
    }

    /**
     * Return the custom cache driver.
     */
    public function __invoke(): CacheRepository
    {
        return $this->driver;
    }
}

enum CacheStoreName: string
{
    case ArrayStore = 'array';
}

enum NumericCacheStoreName: int
{
    case Zero = 0;
}
