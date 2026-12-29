<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use __PHP_Incomplete_Class;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Events\CacheFailedOver;
use Hypervel\Cache\Events\CacheLocksFlushed;
use Hypervel\Cache\MemoizedStore;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\SessionStore;
use Hypervel\Cache\StorageStore;
use Hypervel\Cache\SwooleStore;
use Hypervel\Cache\SwooleTableManager;
use Hypervel\Cache\TagMode;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Filesystem\Factory as FilesystemFactory;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Contracts\Session\Session;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Events\Dispatcher as Event;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\Concerns\InteractsWithSwooleTables;
use Hypervel\Redis\PhpRedisConnection;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Redis\Pool\RedisPool;
use Hypervel\Tests\Cache\Fixtures\ArrayFilesystem;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis;
use ReflectionProperty;
use RuntimeException;
use stdClass;

use function array_keys;
use function array_unique;
use function array_values;
use function count;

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

    public function testFailoverDriverPassesItsConfiguredNameToFailoverEvents(): void
    {
        $app = $this->getApp([
            'cache' => [
                'stores' => [
                    'primary' => ['driver' => 'primary'],
                    'secondary' => ['driver' => 'secondary'],
                    'resilient' => [
                        'driver' => 'failover',
                        'stores' => ['primary', 'secondary'],
                    ],
                ],
            ],
        ]);
        $failure = new RuntimeException('primary unavailable');
        $primary = Double::for(Store::class)->strict();
        $primary->expects('get')->with('key')->throws($failure);
        $secondary = Double::for(Store::class)->strict();
        $secondary->expects('get')->with('key')->returns('value');
        $captured = null;
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(CacheFailedOver::class)->returns(true);
        $events->expects('dispatch')->resolves(function (CacheFailedOver $event) use (&$captured): void {
            $captured = $event;
        });
        $app->instance(Dispatcher::class, $events);

        $cacheManager = new CacheManager($app);
        $cacheManager->extend('primary', fn (): Repository => new Repository($primary));
        $cacheManager->extend('secondary', fn (): Repository => new Repository($secondary));

        $this->assertSame('value', $cacheManager->store('resilient')->get('key'));
        $this->assertInstanceOf(CacheFailedOver::class, $captured);
        $this->assertSame('resilient', $captured->failoverStoreName);
        $this->assertSame('primary', $captured->storeName);
        $this->assertSame($failure, $captured->exception);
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
            'self failover' => [[
                'main' => ['driver' => 'failover', 'stores' => ['main']],
            ], 'main -> main'],
            'nested mixed cycle' => [[
                'main' => ['driver' => 'stack', 'stores' => ['first']],
                'first' => ['driver' => 'failover', 'stores' => ['second']],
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

        $this->assertTrue($repository->put('key', 'value', 60));
        $this->assertSame('value', $repository->get('key'));
    }

    /**
     * Provide valid nested and shared store definitions.
     */
    public static function acyclicStores(): array
    {
        return [
            'nested' => [[
                'main' => ['driver' => 'failover', 'stores' => ['nested']],
                'nested' => ['driver' => 'stack', 'stores' => ['leaf' => ['ttl' => 60]]],
                'leaf' => ['driver' => 'array'],
            ]],
            'shared child' => [[
                'main' => ['driver' => 'stack', 'stores' => ['first', 'second']],
                'first' => ['driver' => 'failover', 'stores' => ['leaf']],
                'second' => ['driver' => 'failover', 'stores' => ['leaf']],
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

        $this->assertTrue($repository->put('key', 'value', 60));
        $this->assertSame('value', $repository->get('key'));
    }

    public function testWrapperValidationRespectsCustomCreators(): void
    {
        $manager = new CacheManager($this->getApp(['cache' => ['default' => 'main', 'stores' => [
            'main' => ['driver' => 'stack', 'stores' => ['custom']],
            'custom' => ['driver' => 'failover', 'stores' => ['custom']],
        ]]]));
        $manager->extend('failover', fn (): Repository => new Repository(new ArrayStore));

        $this->assertSame([], $manager->getDefaultStoreNamesForDriver('failover'));
        $repository = $manager->store('main');

        $this->assertTrue($repository->put('key', 'value', 60));
        $this->assertSame('value', $repository->get('key'));
    }

    public function testGetStoreNamesForDriverTraversesNamedStackAndFailoverIncludingCustomDrivers(): void
    {
        $manager = new CacheManager($this->getApp(['cache' => ['default' => 'mixed_stack', 'stores' => [
            'array' => ['driver' => 'array'],
            'db' => ['driver' => 'Database'],
            'custom_db' => ['driver' => 'database'],
            'tenant' => ['driver' => 'tenant', 'store' => 'array'],
            'tenant_wrong_case' => ['driver' => 'Tenant', 'store' => 'array'],
            'layered' => ['driver' => 'stack', 'stores' => ['array', 'fallback']],
            'fallback' => ['driver' => 'failover', 'stores' => ['tenant', 'array']],
            'mixed_stack' => ['driver' => 'Stack', 'stores' => ['mixed_failover' => ['ttl' => 60], 'custom_db', 'db']],
            'mixed_failover' => ['driver' => 'Failover', 'stores' => ['tenant', 'tenant_wrong_case', 'array']],
            'shadowed_failover' => ['driver' => 'fail_over', 'stores' => ['tenant']],
        ]]]));
        $manager->extend('database', fn (): Repository => new Repository(new ArrayStore));
        $manager->extend('tenant', fn (): Repository => new Repository(new ArrayStore));
        $manager->extend('fail_over', fn (): Repository => new Repository(new ArrayStore));

        $this->assertSame(['tenant'], $manager->getStoreNamesForDriver('tenant', 'layered'));
        $this->assertSame(['tenant'], $manager->getStoreNamesForDriver('tenant', 'fallback'));
        $this->assertSame(['tenant'], $manager->getStoreNamesForDriver('tenant', 'mixed_stack'));
        $this->assertSame(['tenant'], $manager->getStoreNamesForDriver('tenant', 'mixed_failover'));
        $this->assertSame([], $manager->getStoreNamesForDriver('tenant', 'shadowed_failover'));
        $this->assertSame(['db'], $manager->getDefaultStoreNamesForDriver('database'));
        $this->assertSame([], $manager->getStoreNamesForDriver('tenant', 'array'));
    }

    public function testMissingFailoverBackupRemainsDeferred(): void
    {
        $app = $this->getApp(['cache' => ['stores' => [
            'main' => ['driver' => 'failover', 'stores' => ['healthy', 'missing']],
            'healthy' => ['driver' => 'array'],
        ]]]);
        $app->instance(Dispatcher::class, new Event);
        $repository = (new CacheManager($app))->store('main');

        $this->assertTrue($repository->put('key', 'value', 60));
        $this->assertSame('value', $repository->get('key'));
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
                    'database' => ['driver' => 'database', 'table' => 'cache'],
                    'file' => ['driver' => 'file', 'path' => __DIR__],
                    'storage' => ['driver' => 'storage', 'disk' => 'test'],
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
        $filesystem = Double::for(FilesystemFactory::class)->strict();
        $filesystem->expects('disk')->with('test')->returns(new ArrayFilesystem);
        $app->instance('filesystem', $filesystem);
        $app->instance(SwooleTableManager::class, new SwooleTableManager($app));
        $manager = new CacheManager($app);
        $policies = [];

        foreach (['array', 'worker', 'database', 'file', 'storage', 'redis', 'swoole'] as $name) {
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

    public function testItCanCreateStorageDriver(): void
    {
        $disk = new ArrayFilesystem;

        $filesystem = Double::for(FilesystemFactory::class)->strict();
        $filesystem->expects('disk')->with('s3')->returns($disk);

        $app = $this->getApp([
            'cache' => [
                'prefix' => 'cache:',
                'serializable_classes' => false,
                'stores' => [
                    'storage' => [
                        'driver' => 'storage',
                        'disk' => 's3',
                        'path' => 'cache',
                    ],
                ],
            ],
        ]);
        $app->instance('filesystem', $filesystem);

        $store = (new CacheManager($app))->store('storage')->getStore();

        $this->assertInstanceOf(StorageStore::class, $store);
        $this->assertSame($disk, $store->getDisk());
        $this->assertSame('cache', $store->getDirectory());
        $this->assertSame('cache:', $store->getPrefix());
        $this->assertTrue($store->put('foo', new stdClass, 60));
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $store->get('foo'));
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

    public function testItResolvesMultiWordInternalDriversUsingStudlyNames(): void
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

    public function testItSetsDefaultDriverChangesGlobalConfig(): void
    {
        $userConfig = [
            'cache' => [
                'default' => 'store_1',
                'stores' => [
                    'store_1' => [
                        'driver' => 'array',
                    ],
                    'store_2' => [
                        'driver' => 'array',
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);
        $cacheManager = new CacheManager($app);

        $cacheManager->setDefaultDriver('><((((@>');

        $this->assertSame('><((((@>', $app->make('config')->get('cache.default'));
    }

    public function testItPurgesMemoizedStoreObjects(): void
    {
        $userConfig = [
            'cache' => [
                'stores' => [
                    'store_1' => [
                        'driver' => 'array',
                    ],
                    'store_2' => [
                        'driver' => 'null',
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);

        $cacheManager = new CacheManager($app);

        $repo1 = $cacheManager->store('store_1');
        $repo2 = $cacheManager->store('store_1');

        $repo3 = $cacheManager->store('store_2');
        $repo4 = $cacheManager->store('store_2');
        $repo5 = $cacheManager->store('store_2');

        $this->assertSame($repo1, $repo2);
        $this->assertSame($repo3, $repo4);
        $this->assertSame($repo3, $repo5);
        $this->assertNotSame($repo1, $repo5);

        $cacheManager->purge('store_1');

        // Make sure a new object is built this time.
        $repo6 = $cacheManager->store('store_1');
        $this->assertNotSame($repo1, $repo6);

        // Make sure Purge does not delete all objects.
        $repo7 = $cacheManager->store('store_2');
        $this->assertSame($repo3, $repo7);
    }

    public function testForgetDriver(): void
    {
        $cacheManager = Double::for(new CacheManager($this->getApp([])))->passthru();

        $cacheManager->expects('resolve')
            ->with('array')
            ->times(4)
            ->returns(Double::for(CacheRepository::class)->strict());

        $cacheManager->expects('getDefaultDriver')
            ->returns('array');

        foreach (['array', ['array'], null] as $option) {
            $cacheManager->store('array');
            $cacheManager->store('array');
            $cacheManager->forgetDriver($option);
            $cacheManager->store('array');
            $cacheManager->store('array');
        }
    }

    public function testForgetDriverForgets(): void
    {
        $userConfig = [
            'cache' => [
                'stores' => [
                    'forget' => [
                        'driver' => 'forget',
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);

        $cacheManager = new CacheManager($app);
        $cacheManager->extend('forget', fn (): Repository => new Repository(new ArrayStore));

        $cacheManager->store('forget')->forever('foo', 'bar');
        $this->assertSame('bar', $cacheManager->store('forget')->get('foo'));
        $cacheManager->forgetDriver('forget');
        $this->assertNull($cacheManager->store('forget')->get('foo'));
    }

    #[DataProvider('memoizedStoresToForget')]
    public function testForgetDriverForgetsTheCallingCoroutinesMemoizedRepository(string $store, bool $forgetConfiguredStores): void
    {
        $stores = [$store => ['driver' => 'array']];
        $cacheManager = new CacheManager($this->getApp(['cache' => ['stores' => $stores]]));
        $firstRepository = $cacheManager->memo($store);
        $firstMemoizedStore = $firstRepository->getStore();

        $this->assertInstanceOf(MemoizedStore::class, $firstMemoizedStore);

        $cacheManager->forgetDriver($forgetConfiguredStores ? array_keys($stores) : $store);

        $secondRepository = $cacheManager->memo($store);
        $secondMemoizedStore = $secondRepository->getStore();

        $this->assertInstanceOf(MemoizedStore::class, $secondMemoizedStore);
        $this->assertNotSame($firstRepository, $secondRepository);
        $this->assertNotSame($firstMemoizedStore->getInnerStore(), $secondMemoizedStore->getInnerStore());
    }

    /**
     * Provide store names and whether to forget them through the configured store keys.
     */
    public static function memoizedStoresToForget(): array
    {
        return [
            'string name' => ['array', false],
            'numeric name from the configured store keys' => ['0', true],
        ];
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

        $second->forgetDriver('array');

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
        $this->assertSame('named', $memo->tags('orders')->getName());
        $this->assertNull($memo->getEventDispatcher());
        $memo->put('key', 'value', 60);
        $memo->get('key');
        $afterFirstRead = count($eventsSeen);
        $memo->get('key');

        $this->assertNotEmpty($eventsSeen);
        $this->assertSame(['named'], array_values(array_unique($eventsSeen)));
        $this->assertCount($afterFirstRead, $eventsSeen);
    }

    public function testMemoizedFailoverLockFlushDispatchesOnceForTheSelectedStore(): void
    {
        $app = $this->getApp(['cache' => ['stores' => [
            'failover' => ['driver' => 'failover', 'stores' => ['primary', 'backup']],
            'primary' => ['driver' => 'array'],
            'backup' => ['driver' => 'array'],
        ]]]);
        $events = new Event($app);
        $app->instance(Dispatcher::class, $events);
        $flushed = [];
        $events->listen(CacheLocksFlushed::class, static function (CacheLocksFlushed $event) use (&$flushed): void {
            $flushed[] = $event->storeName;
        });

        $this->assertTrue((new CacheManager($app))->memo('failover')->flushLocks());
        $this->assertSame(['primary'], $flushed);
    }

    public function testThrowExceptionWhenUnknownDriverIsUsed(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Driver [unknown_taxi_driver] is not supported.'));

        $userConfig = [
            'cache' => [
                'stores' => [
                    'my_store' => [
                        'driver' => 'unknown_taxi_driver',
                    ],
                ],
            ],
        ];

        $app = $this->getApp($userConfig);

        $cacheManager = new CacheManager($app);

        $cacheManager->store('my_store');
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

    public function testRedisDriverDefaultsToIntersectionTaggingMode(): void
    {
        $userConfig = [
            'cache' => [
                'prefix' => 'test',
                'stores' => [
                    'redis' => [
                        'driver' => 'redis',
                        'connection' => 'default',
                    ],
                ],
            ],
        ];

        $app = $this->getAppWithRedis($userConfig);
        $cacheManager = new CacheManager($app);

        $repository = $cacheManager->store('redis');
        $store = $repository->getStore();

        $this->assertInstanceOf(RedisStore::class, $store);
        $this->assertSame(TagMode::All, $store->getTagMode());
    }

    public function testRedisDriverUsesConfiguredTagMode(): void
    {
        $userConfig = [
            'cache' => [
                'prefix' => 'test',
                'stores' => [
                    'redis' => [
                        'driver' => 'redis',
                        'connection' => 'default',
                        'tag_mode' => 'any',
                    ],
                ],
            ],
        ];

        $app = $this->getAppWithRedis($userConfig);
        $cacheManager = new CacheManager($app);

        $repository = $cacheManager->store('redis');
        $store = $repository->getStore();

        $this->assertInstanceOf(RedisStore::class, $store);
        $this->assertSame(TagMode::Any, $store->getTagMode());
    }

    public function testRedisDriverRejectsInvalidTagMode(): void
    {
        $userConfig = [
            'cache' => [
                'prefix' => 'test',
                'stores' => [
                    'redis' => [
                        'driver' => 'redis',
                        'connection' => 'default',
                        'tag_mode' => 'invalid',
                    ],
                ],
            ],
        ];

        $app = $this->getAppWithRedis($userConfig);
        $cacheManager = new CacheManager($app);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(
            'Invalid cache tag mode [invalid]. Supported modes are [any, all].'
        );

        $cacheManager->store('redis');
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

        // This repository will not have an event dispatcher as 'events' is false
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
                ],
            ],
        ]);
        $cacheManager = new CacheManager($app);

        $store = $cacheManager->store(NumericCacheStoreName::Zero);

        $this->assertInstanceOf(ArrayStore::class, $store->getStore());
        $this->assertSame($store, $cacheManager->store('0'));
        $this->assertNotSame($store, $cacheManager->store());
    }

    public function testEmptyStoreNameRemainsExplicit(): void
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
        $this->expectExceptionMessageIsOrContains('Cache store [] is not defined.');

        $cacheManager->store('');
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

        $store = $cacheManager->driver(CacheStoreName::ArrayStore);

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

    public function testForgetDriverAcceptsEnum(): void
    {
        $app = $this->getApp([
            'cache' => [
                'stores' => [
                    'array' => ['driver' => 'array'],
                ],
            ],
        ]);
        $cacheManager = new CacheManager($app);

        $repo1 = $cacheManager->store(CacheStoreName::ArrayStore);
        $cacheManager->forgetDriver(CacheStoreName::ArrayStore);
        $repo2 = $cacheManager->store(CacheStoreName::ArrayStore);

        $this->assertNotSame($repo1, $repo2);
    }

    public function testPurgeAcceptsEnum(): void
    {
        $app = $this->getApp([
            'cache' => [
                'stores' => [
                    'array' => ['driver' => 'array'],
                ],
            ],
        ]);
        $cacheManager = new CacheManager($app);

        $repo1 = $cacheManager->store(CacheStoreName::ArrayStore);
        $cacheManager->purge(CacheStoreName::ArrayStore);
        $repo2 = $cacheManager->store(CacheStoreName::ArrayStore);

        $this->assertNotSame($repo1, $repo2);
    }

    public function testSetDefaultDriverAcceptsEnum(): void
    {
        $app = $this->getApp([
            'cache' => [
                'default' => 'old',
                'stores' => [],
            ],
        ]);
        $cacheManager = new CacheManager($app);

        $cacheManager->setDefaultDriver(CacheStoreName::ArrayStore);

        $this->assertSame('array', $app->get('config')->get('cache.default'));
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
