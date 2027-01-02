<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Foundation\Testing\Attributes\SetUp;
use Hypervel\Foundation\Testing\Attributes\TearDown;
use Hypervel\Foundation\Testing\DatabaseConnectionResolver;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Foundation\Testing\WithFaker;
use Hypervel\Foundation\Testing\WithoutMiddleware;
use Hypervel\ObjectPool\PoolManager as ObjectPoolManager;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Facades\ParallelTesting;
use ReflectionClass;
use Throwable;

use function array_keys;
use function method_exists;

trait InteractsWithTestCaseLifecycle
{
    /**
     * Attributed lifecycle methods in declaration order for each loaded test trait.
     *
     * @var array<class-string, list<array{string, bool, bool}>>
     */
    private static array $traitLifecycleMethods = [];

    /**
     * The application instance.
     */
    protected ApplicationContract $app;

    /**
     * The callbacks that should be run after the application is created.
     *
     * @var array<int, callable>
     */
    protected array $afterApplicationCreatedCallbacks = [];

    /**
     * The callbacks that should be run after the application is refreshed.
     *
     * @var array<int, callable>
     */
    protected array $afterApplicationRefreshedCallbacks = [];

    /**
     * The callbacks that should be run before the application is destroyed.
     *
     * @var array<int, callable>
     */
    protected array $beforeApplicationDestroyedCallbacks = [];

    /**
     * The exception thrown while running an application destruction callback.
     */
    protected ?Throwable $callbackException = null;

    /**
     * Indicates if we have made it through the base setUp function.
     */
    protected bool $setUpHasRun = false;

    /**
     * Indicates if the application refreshed callbacks have started running.
     */
    protected bool $afterApplicationRefreshedCallbacksStarted = false;

    /**
     * Set up the test environment.
     *
     * @internal
     */
    protected function setUpTheTestEnvironment(): void
    {
        if ($this->defaultHeaders !== []) {
            $headers = $this->defaultHeaders;
            $this->flushHeaders()->withHeaders($headers);
        }

        Facade::clearResolvedInstances();

        if (! isset($this->app)) {
            $this->refreshApplication();

            ParallelTesting::callSetUpTestCaseCallbacks($this);
        }

        // Reset after Application exists so container-change detection works correctly
        // and rebinding hooks are registered on the current container.
        DatabaseConnectionResolver::resetCachedConnections();

        // A provider's boot query may still hold the only session the setup coroutine can borrow.
        if (! Coroutine::inCoroutine() && $this->app->resolved('db.resolver')) {
            ConnectionResolver::releaseIdleConnections();
        }

        $this->runInCoroutine(function () {
            $this->afterApplicationRefreshedCallbacksStarted = true;

            foreach ($this->afterApplicationRefreshedCallbacks as $callback) {
                $callback();
            }

            $this->setUpTraits();

            // Preserve transaction manager context for the test coroutine.
            // RefreshDatabase stores transaction state in Context, but setUpTraits runs
            // in a temporary coroutine. Copy to non-coroutine context so the test
            // coroutine (which copies from nonCoroutineContext) can access it.
            $this->preserveTransactionContext();
        });

        foreach ($this->afterApplicationCreatedCallbacks as $callback) {
            $callback();
        }

        $this->setUpHasRun = true;
    }

    /**
     * Clean up the testing environment before the next test.
     *
     * @internal
     *
     * @throws Throwable
     */
    protected function tearDownTheTestEnvironment(): void
    {
        $exception = null;
        $app = $this->app ?? null;

        // The teardown coroutine may need the only session in the test's pool.
        try {
            if ($app !== null && ! Coroutine::inCoroutine() && $app->resolved('db.resolver')) {
                $resolver = $app->make('db.resolver');
                if ($resolver instanceof ConnectionResolver) {
                    $resolver->releaseConnections();
                }
            }
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        try {
            $this->runInCoroutine(
                fn () => $this->callBeforeApplicationDestroyedCallbacks()
            );
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($this->callbackException !== null) {
            $exception = Coroutine::preferCancellation($exception, $this->callbackException);
        }

        if ($app !== null) {
            try {
                ParallelTesting::callTearDownTestCaseCallbacks($this);
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }

            try {
                $this->disconnectDatabaseConnections();
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }

            try {
                if ($app->resolved(ObjectPoolManager::class)) {
                    $this->runInCoroutine(fn () => $app->make(ObjectPoolManager::class)->purgeAll());
                }
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }

            try {
                $app->flush();
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        $this->forgetTestApplication();
        $this->originalDeprecationHandler = null;
        $this->serverVariables = [];
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->afterApplicationCreatedCallbacks = [];
        $this->beforeApplicationDestroyedCallbacks = [];
        $this->callbackException = null;
        $this->setUpHasRun = false;
        // Refreshed callbacks are kept so a reloaded application runs them again.
        $this->afterApplicationRefreshedCallbacksStarted = false;

        try {
            $this->flushState();
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    final protected function forgetTestApplication(): void
    {
        // @phpstan-ignore unset.possiblyHookedProperty (test classes may redeclare the property, and none hooks it)
        unset($this->app);
    }

    /**
     * Reset static state between test executions.
     */
    protected function flushState(): void
    {
        // Other framework static state is reset by AfterEachTestSubscriber.
        HandleExceptions::flushState($this);
    }

    /**
     * Disconnect every resolved database connection of the application.
     *
     * @throws Throwable
     */
    protected function disconnectDatabaseConnections(): void
    {
        $exception = null;

        try {
            $this->runInCoroutine(
                fn () => DatabaseConnectionResolver::flushCachedConnections()
            );
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        // An application reload keeps the test coroutine and its connection keys alive.
        try {
            if (Coroutine::inCoroutine() && $this->app->resolved('db') && $this->app->resolved(PoolManager::class)) {
                $database = $this->app->make('db');

                if ($database instanceof DatabaseManager) {
                    foreach (array_keys($this->app->make(PoolManager::class)->getPools()) as $name) {
                        try {
                            $database->purge((string) $name);
                        } catch (Throwable $throwable) {
                            $exception = Coroutine::preferCancellation($exception, $throwable);
                        }
                    }
                }
            }
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        try {
            // Use a separate coroutine so destroyed callbacks release their
            // borrowed connections through defer before the pools are closed.
            if ($this->app->resolved(PoolManager::class)) {
                $this->runInCoroutine(
                    fn () => $this->app->make(PoolManager::class)->purgeAll()
                );
            }
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Boot the testing helper traits.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits(): array
    {
        $uses = $this->traitsUsedByTest ??= class_uses_recursive(static::class);

        if (isset($uses[WithFaker::class])) {
            $this->setUpFaker();
        }

        if (! $this->runsTestsInCoroutine() && (isset($uses[RefreshDatabase::class]) || isset($uses[DatabaseTransactions::class]))) {
            $resolver = $this->app->make('db.resolver');
            if ($resolver instanceof DatabaseConnectionResolver) {
                // @phpstan-ignore method.notFound (provided by both transaction traits, checked above)
                $resolver->ensureSharedConnections($this->connectionsToTransact());
            }
        }

        $this->setUpDatabaseTraits($uses);

        if (isset($uses[WithoutMiddleware::class])) {
            $this->disableMiddlewareForAllTests(); // @phpstan-ignore method.notFound (provided by WithoutMiddleware, checked above)
        }

        foreach ($uses as $trait) {
            if ($this->setUpTheTestEnvironmentTraitToBeIgnored($trait)) {
                continue;
            }

            $name = class_basename($trait);

            if (method_exists($this, $method = 'setUp' . $name)) {
                $this->{$method}();
            }

            if (method_exists($this, $method = 'tearDown' . $name)) {
                $this->beforeApplicationDestroyed(fn () => $this->{$method}());
            }

            foreach (self::$traitLifecycleMethods[$trait] ??= self::traitLifecycleMethods($trait) as [$method, $setUp, $tearDown]) {
                if ($setUp) {
                    $this->{$method}();
                }

                if ($tearDown) {
                    $this->beforeApplicationDestroyed(fn () => $this->{$method}());
                }
            }
        }

        return $uses;
    }

    /**
     * Find setup and teardown hooks without retaining the test instance.
     *
     * @param class-string $trait
     * @return list<array{string, bool, bool}>
     */
    private static function traitLifecycleMethods(string $trait): array
    {
        $hooks = [];

        foreach ((new ReflectionClass($trait))->getMethods() as $method) {
            $setUp = $method->getAttributes(SetUp::class) !== [];
            $tearDown = $method->getAttributes(TearDown::class) !== [];

            if ($setUp || $tearDown) {
                $hooks[] = [$method->getName(), $setUp, $tearDown];
            }
        }

        return $hooks;
    }

    /**
     * Determine if the trait should be skipped when setting up the test environment.
     *
     * @param class-string $use
     */
    protected function setUpTheTestEnvironmentTraitToBeIgnored(string $use): bool
    {
        return false;
    }

    /**
     * Set up database-related testing traits.
     *
     * Override this method to customize database trait initialization order,
     * e.g. to process test attributes before migrations run.
     *
     * @param array<class-string, class-string> $uses
     */
    protected function setUpDatabaseTraits(array $uses): void
    {
        $this->forgetStaleMigrationState($uses);

        if (isset($uses[RefreshDatabase::class])) {
            $this->refreshDatabase(); // @phpstan-ignore method.notFound (provided by RefreshDatabase, checked above)
        }

        if (isset($uses[DatabaseMigrations::class])) {
            $this->runDatabaseMigrations(); // @phpstan-ignore method.notFound (provided by DatabaseMigrations, checked above)
        }

        if (isset($uses[DatabaseTruncation::class])) {
            $this->truncateDatabaseTables(); // @phpstan-ignore method.notFound (provided by DatabaseTruncation, checked above)
        }

        if (isset($uses[DatabaseTransactions::class])) {
            $this->beginDatabaseTransaction(); // @phpstan-ignore method.notFound (provided by DatabaseTransactions, checked above)
        }
    }

    /**
     * Forget retained migration state when an in-memory database is missing or its settings changed.
     *
     * @param array<class-string, class-string> $uses
     */
    protected function forgetStaleMigrationState(array $uses): void
    {
        if (! isset($uses[RefreshDatabase::class]) && ! isset($uses[DatabaseTruncation::class])) {
            return;
        }

        // SQLite applies settings such as foreign key enforcement when opening the PDO.
        // Rebuild all fixture tables together so none survive on a second connection.
        foreach (RefreshDatabaseState::$inMemoryConnectionConfigurations as $name => $configuration) {
            if (isset(RefreshDatabaseState::$inMemoryConnections[$name])
                && ($this->app->make('config')->array('database.connections', [])[ConnectionName::parse((string) $name)->base] ?? null) !== $configuration) {
                RefreshDatabaseState::$inMemoryConnections = [];
                RefreshDatabaseState::$inMemoryConnectionConfigurations = [];
                RefreshDatabaseState::$migrated = false;
                return;
            }
        }

        if (! RefreshDatabaseState::$migrated) {
            return;
        }

        if (
            (isset($uses[RefreshDatabase::class]) && $this->hasMissingInMemoryDatabaseForRefresh()) // @phpstan-ignore method.notFound (provided by RefreshDatabase, checked first)
            || (isset($uses[DatabaseTruncation::class]) && $this->hasMissingInMemoryDatabaseForTruncation()) // @phpstan-ignore method.notFound (provided by DatabaseTruncation, checked first)
        ) {
            // A persistent database's migrated flag does not describe an uncached in-memory database.
            RefreshDatabaseState::$migrated = false;
        }
    }

    /**
     * Clean up the testing environment before the next test case.
     *
     * @internal
     */
    public static function tearDownAfterClassUsingTestCase(): void
    {
    }

    /**
     * Register a callback to be run after the application is refreshed.
     *
     * The callbacks run before the test case's traits are set up, and again for each reloaded application.
     */
    public function afterApplicationRefreshed(callable $callback): void
    {
        $this->afterApplicationRefreshedCallbacks[] = $callback;

        if ($this->afterApplicationRefreshedCallbacksStarted) {
            $callback();
        }
    }

    /**
     * Register a callback to be run after the application is created.
     */
    public function afterApplicationCreated(callable $callback): void
    {
        $this->afterApplicationCreatedCallbacks[] = $callback;

        if ($this->setUpHasRun) {
            $callback();
        }
    }

    /**
     * Register a callback to be run before the application is destroyed.
     */
    protected function beforeApplicationDestroyed(callable $callback): void
    {
        $this->beforeApplicationDestroyedCallbacks[] = $callback;
    }

    /**
     * Execute the application's pre-destruction callbacks.
     */
    protected function callBeforeApplicationDestroyedCallbacks(): void
    {
        foreach ($this->beforeApplicationDestroyedCallbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $e) {
                $this->callbackException = Coroutine::preferCancellation($this->callbackException, $e);
            }
        }

        // Fixture callbacks can still need their tables, regardless of registration order.
        if (method_exists($this, 'wipeRefreshedDatabases')) {
            try {
                $this->wipeRefreshedDatabases();
            } catch (Throwable $exception) {
                $this->callbackException = Coroutine::preferCancellation($this->callbackException, $exception);
            }
        }
    }

    /**
     * Preserve transaction manager context for the test coroutine.
     *
     * RefreshDatabase and DatabaseTransactions store transaction state in Context.
     * Since setUpTraits runs in a temporary coroutine (separate from the test method's
     * coroutine), we must copy this state to non-coroutine context. The test coroutine
     * restores the same transaction state explicitly; normal context copying
     * omits it so child coroutines cannot inherit their parent's transactions.
     */
    protected function preserveTransactionContext(): void
    {
        DatabaseTransactionsManager::copyToNonCoroutineState();
    }
}
