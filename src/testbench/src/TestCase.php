<?php

declare(strict_types=1);

namespace Hypervel\Testbench;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Foundation\Testing\TestCase as BaseTestCase;
use Hypervel\Support\Facades\Facade;
use Hypervel\Testbench\Attributes\DefineDatabase;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Testbench\Attributes\WithMigration;
use RuntimeException;
use Swoole\Timer;
use Throwable;

use function array_unshift;
use function in_array;

/**
 * Base test case for package testing with testbench features.
 *
 * Methods below are provided by traits that child test classes may use.
 * The setUpTraits() method checks for trait usage before calling these.
 *
 * @method void refreshDatabase()
 * @method void runDatabaseMigrations()
 * @method void truncateDatabaseTables()
 * @method void beginDatabaseTransaction()
 * @method void disableMiddlewareForAllTests()
 */
class TestCase extends BaseTestCase implements Contracts\TestCase
{
    use Concerns\Testing;

    /**
     * The base URL to use while testing the application.
     */
    protected string $baseUrl = 'http://localhost';

    /**
     * Automatically loads environment variables when available.
     */
    protected bool $loadEnvironmentVariables = true;

    /**
     * Setup the test environment.
     */
    protected function setUp(): void
    {
        $this->setUpTheTestbenchEnvironment();
    }

    /**
     * Set up the Testbench environment.
     *
     * Application reloads call this directly, so the test case's own setUp() runs only once.
     *
     * @internal
     */
    protected function setUpTheTestbenchEnvironment(): void
    {
        if ($this->withoutBootingFramework()) {
            parent::setUp();
            return;
        }

        Bootstrapper::bootstrap();

        $this->afterApplicationCreated(function () {
            Timer::clearAll();
            CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
            CoordinatorManager::clear(Constants::WORKER_EXIT);
        });

        $setupHasRun = false;
        $setup = function () use (&$setupHasRun): void {
            if ($setupHasRun) {
                return;
            }

            $setupHasRun = true;

            parent::setUp();

            $this->preservePackageManifestCache();

            $this->baseUrl = config()->nullableString('app.url') ?? $this->baseUrl;

            // Execute BeforeEach attributes INSIDE coroutine context
            // (matches where setUpTraits runs in Foundation TestCase)
            $this->runInCoroutine(fn () => $this->setUpTheTestEnvironmentUsingTestCase());
        };

        if ($this->testCaseSetUpCallback instanceof Closure) {
            ($this->testCaseSetUpCallback)($setup);
        }

        if (! $setupHasRun) {
            $setup();
        }
    }

    /**
     * Preserve the package manifest cache for the duration of the test.
     */
    protected function preservePackageManifestCache(): void
    {
        $files = new Filesystem;
        $path = $this->app->getCachedPackagesPath();
        $existed = $files->isFile($path);
        $contents = $existed ? $files->get($path) : '';

        $this->beforeApplicationDestroyed(static function () use ($files, $path, $existed, $contents): void {
            $exists = $files->isFile($path);

            if (! $existed) {
                if ($exists && ! $files->delete($path) && $files->isFile($path)) {
                    throw new RuntimeException("Unable to delete the test-owned package manifest cache [{$path}].");
                }

                return;
            }

            if ($exists && $files->get($path) === $contents) {
                return;
            }

            $files->replace($path, $contents);
        });
    }

    /**
     * Set up database-related testing traits.
     *
     * Start Workbench before processing database attributes, so its migrations
     * and seeders are registered before the database is migrated, refreshed or truncated.
     *
     * @param array<class-string, class-string> $uses
     */
    protected function setUpDatabaseTraits(array $uses): void
    {
        if (isset($uses[Concerns\WithWorkbench::class])) {
            $this->setUpWithWorkbench(); // @phpstan-ignore method.notFound (provided by WithWorkbench, checked above)
        }

        // Reset before database attributes register paths against retained schema state.
        $this->prepareDatabaseForMethod($uses);
        $this->forgetStaleMigrationState($uses);

        $this->setUpDatabaseRequirements(function () use ($uses): void {
            if (isset($uses[RefreshDatabase::class])) {
                $this->refreshDatabase();
            }

            if (isset($uses[DatabaseMigrations::class])) {
                $this->runDatabaseMigrations();
            }

            if (isset($uses[DatabaseTruncation::class])) {
                $this->truncateDatabaseTables();
            }
        });

        if (isset($uses[DatabaseTransactions::class])) {
            $this->beginDatabaseTransaction();
        }
    }

    /**
     * Skip Workbench's convention hook because it runs before database setup.
     *
     * @param class-string $use
     */
    protected function setUpTheTestEnvironmentTraitToBeIgnored(string $use): bool
    {
        return $use === Concerns\WithWorkbench::class;
    }

    /**
     * Isolate method-specific migration sets from the retained class schema.
     *
     * @param array<class-string, class-string> $uses
     */
    protected function prepareDatabaseForMethod(array $uses): void
    {
        if (! isset($uses[DatabaseTruncation::class]) && ! isset($uses[RefreshDatabase::class])) {
            return;
        }

        // Most config and environment changes don't affect tables. Rebuilding for each
        // would defeat schema reuse. Tests that change the schema declare it explicitly.
        foreach (self::resolvedMethodTestingFeatures(static::class, $this->name()) as $feature) {
            if (! in_array($feature['key'], [WithMigration::class, DefineDatabase::class], true)) {
                continue;
            }

            // DefineDatabase's beforeEach hook runs after the database traits.
            ResetRefreshDatabaseState::run();

            $this->beforeApplicationDestroyed(static function (): void {
                ResetRefreshDatabaseState::run();
            });

            return;
        }
    }

    /**
     * Refresh the application instance.
     */
    protected function refreshApplication(): void
    {
        try {
            $this->app = $this->createApplication();
        } catch (Throwable $exception) {
            // Failed creation flushes the replacement. Restore the previous container
            // and facades so framework teardown can run.
            if ($this->app !== null) {
                /** @var Application $application */
                $application = $this->app;

                Container::setInstance($application);
                Facade::clearResolvedInstances();
                Facade::setFacadeApplication($application);
            }

            throw $exception;
        }

        // Setup routes after application is created (providers are booted).
        $this->setUpApplicationRoutes($this->app);
    }

    /**
     * Clean up the testing environment before the next test.
     */
    protected function tearDown(): void
    {
        $this->tearDownTheTestbenchEnvironment();
    }

    /**
     * Clean up the Testbench environment.
     *
     * Application reloads call this directly, so the test case's own tearDown() runs only once.
     *
     * @internal
     */
    protected function tearDownTheTestbenchEnvironment(): void
    {
        if ($this->withoutBootingFramework()) {
            parent::tearDown();
            return;
        }

        $exception = null;

        $teardownHasRun = false;
        $teardown = function () use (&$teardownHasRun): void {
            if ($teardownHasRun) {
                return;
            }

            $teardownHasRun = true;
            $exception = null;

            try {
                // Execute AfterEach attributes INSIDE coroutine context.
                $this->runInCoroutine(fn () => $this->tearDownTheTestEnvironmentUsingTestCase());
            } catch (Throwable $throwable) {
                $exception = $throwable;
            }

            try {
                parent::tearDown();
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }

            if ($exception !== null) {
                throw $exception;
            }
        };

        try {
            ($this->testCaseTearDownCallback ?? static function (Closure $parent): void {
                $parent();
            })($teardown);
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        if (! $teardownHasRun) {
            try {
                $teardown();
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        $this->testCaseSetUpCallback = null;
        $this->testCaseTearDownCallback = null;

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Register a callback to be run before the application is destroyed.
     *
     * Callbacks run newest first, so later setup is cleaned up before the setup it depends on.
     */
    public function beforeApplicationDestroyed(callable $callback): void
    {
        array_unshift($this->beforeApplicationDestroyedCallbacks, $callback);
    }

    /**
     * Prepare the testing environment before the running the test case.
     */
    public static function setUpBeforeClass(): void
    {
        static::setUpBeforeClassUsingPHPUnit();

        // Each package test class can load different migrations or configure them differently.
        if ((static::usesRefreshDatabaseTestingConcern() || static::usesTestingConcern(DatabaseTruncation::class))
            && ! static::resolvePhpUnitAttributesForMethod(static::class)->has(ResetRefreshDatabaseState::class)) {
            static::usesTestingFeature(new ResetRefreshDatabaseState);
        }

        static::setUpBeforeClassUsingTestCase();
    }

    /**
     * Clean up the testing environment before the next test case.
     */
    public static function tearDownAfterClass(): void
    {
        $exception = null;

        try {
            static::tearDownAfterClassUsingTestCase();
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        try {
            static::tearDownAfterClassUsingPHPUnit();
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }
    }
}
