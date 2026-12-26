<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\ConnectionPool\Connection as PoolConnection;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseConnectionResolver;
use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Foundation\Testing\TestCase as FoundationTestCase;
use Hypervel\ObjectPool\PoolManager as ObjectPoolManager;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting as ParallelTestingService;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;

use function array_flip;

class InteractsWithTestCaseLifecycleTest extends TestCase
{
    use VerifiesDoubles;

    public function testLazyDatabaseTraitIsBootedOnceThroughRefreshDatabaseDependency(): void
    {
        $testCase = new FoundationLazyDatabaseTraitsTestCaseFixture('testPlaceholder');
        $connections = RefreshDatabaseState::$inMemoryConnections;
        $configurations = RefreshDatabaseState::$inMemoryConnectionConfigurations;
        $migrated = RefreshDatabaseState::$migrated;

        try {
            RefreshDatabaseState::$inMemoryConnections = ['previous' => Double::for(PDO::class)->strict()->instance()];
            RefreshDatabaseState::$inMemoryConnectionConfigurations = ['previous' => ['database' => ':memory:']];
            RefreshDatabaseState::$migrated = true;

            $testCase->bootDatabaseTraits($this->app);

            $this->assertSame(1, $testCase->refreshDatabaseCalls());
        } finally {
            RefreshDatabaseState::$inMemoryConnections = $connections;
            RefreshDatabaseState::$inMemoryConnectionConfigurations = $configurations;
            RefreshDatabaseState::$migrated = $migrated;
        }
    }

    public function testFoundationTeardownAttemptsEveryPhaseAndPreservesTheEarliestFailure(): void
    {
        $steps = [];
        $applicationAtFlush = null;
        $callbackException = new RuntimeException('callback failed');
        $databaseException = new RuntimeException('database cleanup failed');
        $poolException = new RuntimeException('pool cleanup failed');
        $parallelException = new RuntimeException('parallel cleanup failed');
        $applicationException = new RuntimeException('application cleanup failed');
        $flushException = new RuntimeException('state cleanup failed');

        $staticProperties = [];

        foreach (['connections', 'pooledConnections', 'containerId', 'rebindingRegistered'] as $property) {
            $reflection = new ReflectionProperty(DatabaseConnectionResolver::class, $property);
            $staticProperties[$property] = $reflection->getValue();
        }

        $parallelTesting = $this->app->make(ParallelTestingService::class);

        try {
            $pooledConnection = Double::for(PoolConnection::class)->strict();
            $pooledConnection->expects('discard')->resolves(
                function () use (&$steps, $databaseException): never {
                    $steps[] = 'database';

                    throw $databaseException;
                }
            );

            (new ReflectionProperty(DatabaseConnectionResolver::class, 'pooledConnections'))
                ->setValue(null, ['default' => $pooledConnection]);

            $poolManager = Double::for(PoolManager::class)->strict();
            $poolManager->expects('purgeAll')->resolves(
                function () use (&$steps, $poolException): never {
                    $steps[] = 'pool';

                    throw $poolException;
                }
            );

            $objectPools = Double::for(ObjectPoolManager::class)->strict();
            $objectPools->expects('purgeAll')->resolves(function () use (&$steps): void {
                $steps[] = 'object pools';
            });

            $app = Double::for(ApplicationContract::class, override: true)->strict();
            $app->expects('resolved')->with('db')->returns(false);
            $app->expects('resolved')->with(PoolManager::class)->returns(true);
            $app->expects('make')->with(PoolManager::class)->returns($poolManager);
            $app->expects('resolved')->with(ObjectPoolManager::class)->returns(true);
            $app->expects('make')->with(ObjectPoolManager::class)->returns($objectPools);
            $app->expects('flush')->resolves(
                function () use (&$steps, $applicationException): never {
                    $steps[] = 'application';

                    throw $applicationException;
                }
            );

            $parallelTestingMock = Double::for(ParallelTestingService::class)->strict();
            $parallelTestingMock->expects('callTearDownTestCaseCallbacks')->resolves(
                function () use (&$steps, $parallelException): never {
                    $steps[] = 'parallel';

                    throw $parallelException;
                }
            );
            ParallelTesting::swap($parallelTestingMock);

            $testCase = new FoundationLifecycleTestCaseFixture('testPlaceholder');
            $testCase->useApplication($app->instance());
            $testCase->registerAfterApplicationCreatedCallback(static function (): void {
            });
            $testCase->registerBeforeApplicationDestroyedCallback(
                function () use (&$steps, $callbackException): never {
                    $steps[] = 'callback:first';

                    throw $callbackException;
                }
            );
            $testCase->registerBeforeApplicationDestroyedCallback(function () use (&$steps): void {
                $steps[] = 'callback:second';
            });
            $testCase->markSetupAsRun();
            $testCase->registerFlushStateCallback(function () use (&$steps, &$applicationAtFlush, $flushException, $testCase): never {
                $steps[] = 'flushState';
                $applicationAtFlush = $testCase->lifecycleState()['app'];

                throw $flushException;
            });

            try {
                $testCase->tearDownEnvironment();
                $this->fail('Expected teardown to rethrow the first callback failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame($callbackException, $exception);
            }

            $this->assertSame([
                'callback:first',
                'callback:second',
                'parallel',
                'database',
                'pool',
                'object pools',
                'application',
                'flushState',
            ], $steps);
            $this->assertNull($applicationAtFlush);
            $this->assertSame([
                'app' => null,
                'afterCallbacks' => [],
                'beforeCallbacks' => [],
                'callbackException' => null,
                'setUpHasRun' => false,
            ], $testCase->lifecycleState());
        } finally {
            ParallelTesting::swap($parallelTesting);

            foreach ($staticProperties as $property => $value) {
                (new ReflectionProperty(DatabaseConnectionResolver::class, $property))->setValue(null, $value);
            }
        }
    }

    public function testFoundationTeardownReportsStateCleanupFailure(): void
    {
        $flushException = new RuntimeException('state cleanup failed');
        $testCase = new FoundationLifecycleTestCaseFixture('testPlaceholder');
        $testCase->registerFlushStateCallback(static function () use ($flushException): never {
            throw $flushException;
        });

        try {
            $testCase->tearDownEnvironment();
            $this->fail('Expected teardown to rethrow the state cleanup failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($flushException, $exception);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFoundationTeardownRunsDestructionCallbacksWithoutAnApplication(bool $canceled): void
    {
        $steps = [];
        $callbackException = new RuntimeException('callback failed');
        $cancellation = $canceled ? new RuntimeException('cleanup failed', previous: new CanceledException) : null;
        $testCase = new FoundationLifecycleTestCaseFixture('testPlaceholder');
        $testCase->registerBeforeApplicationDestroyedCallback(
            function () use (&$steps, $callbackException): never {
                $steps[] = 'callback:first';

                throw $callbackException;
            }
        );
        $testCase->registerBeforeApplicationDestroyedCallback(function () use (&$steps, $cancellation): void {
            $steps[] = 'callback:second';

            if ($cancellation !== null) {
                throw $cancellation;
            }
        });
        $testCase->markSetupAsRun();

        try {
            $testCase->tearDownEnvironment();
            $this->fail('Expected teardown to propagate the callback failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cancellation ?? $callbackException, $exception);
        }

        $this->assertSame(['callback:first', 'callback:second'], $steps);
        $this->assertSame([
            'app' => null,
            'afterCallbacks' => [],
            'beforeCallbacks' => [],
            'callbackException' => null,
            'setUpHasRun' => false,
        ], $testCase->lifecycleState());
    }

    public function testDatabaseConnectionsAreDisconnectedWhenTheTestEnvironmentIsTornDown(): void
    {
        $connection = DB::connection();

        $this->assertNotNull($connection->getPdo());

        $testCase = new FoundationLifecycleTestCaseFixture('testPlaceholder');
        $testCase->useApplication($this->app);
        $testCase->disconnectDatabaseConnections();

        $this->assertNull($connection->getRawPdo());
    }

    public function testTearDownWithoutDatabaseManager(): void
    {
        $application = new Application;

        $application->instance('db', new stdClass);

        $this->tearDownApplication($application);

        $this->assertFalse($application->bound('db'));
    }

    public function testTearDownWithMockedDatabaseManager(): void
    {
        $application = new Application;

        $application->instance('db', Double::for(DatabaseManager::class)->strict()->instance());

        $this->tearDownApplication($application);

        $this->assertFalse($application->bound('db'));
    }

    private function tearDownApplication(Application $application): void
    {
        $application->instance(ParallelTestingService::class, new ParallelTestingService($application));

        Facade::setFacadeApplication($application);

        try {
            $testCase = new FoundationLifecycleTestCaseFixture('testPlaceholder');
            $testCase->useApplication($application);
            $testCase->tearDownEnvironment();
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
            Facade::clearResolvedInstances();
        }
    }
}

class FoundationLifecycleTestCaseFixture extends FoundationTestCase
{
    protected ?Closure $flushStateCallback = null;

    public function testPlaceholder(): void
    {
    }

    public function useApplication(ApplicationContract $app): void
    {
        $this->app = $app;
    }

    public function registerAfterApplicationCreatedCallback(callable $callback): void
    {
        $this->afterApplicationCreatedCallbacks[] = $callback;
    }

    public function registerBeforeApplicationDestroyedCallback(callable $callback): void
    {
        $this->beforeApplicationDestroyed($callback);
    }

    public function markSetupAsRun(): void
    {
        $this->setUpHasRun = true;
    }

    public function tearDownEnvironment(): void
    {
        $this->tearDownTheTestEnvironment();
    }

    public function disconnectDatabaseConnections(): void
    {
        parent::disconnectDatabaseConnections();
    }

    public function lifecycleState(): array
    {
        return [
            'app' => $this->app ?? null,
            'afterCallbacks' => $this->afterApplicationCreatedCallbacks,
            'beforeCallbacks' => $this->beforeApplicationDestroyedCallbacks,
            'callbackException' => $this->callbackException,
            'setUpHasRun' => $this->setUpHasRun,
        ];
    }

    /**
     * Register the callback used to observe state cleanup.
     */
    public function registerFlushStateCallback(callable $callback): void
    {
        $this->flushStateCallback = Closure::fromCallable($callback);
    }

    /**
     * Reset static state between test executions.
     */
    protected function flushState(): void
    {
        parent::flushState();

        $this->flushStateCallback?->__invoke();
    }
}

class FoundationLazyDatabaseTraitsTestCaseFixture extends FoundationTestCase
{
    use LazilyRefreshDatabase;

    protected int $refreshDatabaseCalls = 0;

    public function testPlaceholder(): void
    {
    }

    public function refreshDatabase(): void
    {
        ++$this->refreshDatabaseCalls;
    }

    /**
     * Set up the database traits against the active application's configuration.
     */
    public function bootDatabaseTraits(ApplicationContract $app): void
    {
        $this->app = $app;
        $this->setUpDatabaseTraits(array_flip(class_uses_recursive(static::class)));
    }

    public function refreshDatabaseCalls(): int
    {
        return $this->refreshDatabaseCalls;
    }
}
