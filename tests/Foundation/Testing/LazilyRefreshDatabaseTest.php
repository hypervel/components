<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\DatabaseManager;
use Hypervel\Foundation\Testing\Attributes\WithoutMigrationEvents;
use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Testing\Fixtures\ConsoleKernelSpy;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[ResetRefreshDatabaseState]
#[WithConfig('database.connections.testing2', ['driver' => 'sqlite', 'database' => ':memory:'])]
class LazilyRefreshDatabaseTest extends TestCase
{
    use LazilyRefreshDatabase {
        refreshTestDatabase as baseRefreshTestDatabase;
    }
    use VerifiesDoubles;

    protected array $connectionsToTransact = ['testing', 'testing2'];

    // Each test observes the first migration through its own kernel spy.
    protected bool $migrateRefresh = true;

    protected int $refreshCount = 0;

    protected int $transactionCount = 0;

    protected int $rollbackCount = 0;

    protected int $afterRefreshCount = 0;

    protected ?Throwable $refreshFailure = null;

    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('database.default', 'testing');
    }

    public function testDatabaseIsRefreshedOnInteraction(): void
    {
        $kernel = new ConsoleKernelSpy;
        $this->app->instance(KernelContract::class, $kernel);

        $database = $this->app->make('db');

        $database->select('select 1');
        $database->select('select 1');

        $this->assertSame([
            ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seed' => false]],
        ], $kernel->calls);
        $this->assertSame([null], $kernel->setArtisanCalls);
        $this->assertSame(1, $this->refreshCount);
        $this->assertSame(1, $this->transactionCount);
        $this->assertSame(1, $this->afterRefreshCount);
        $this->assertTrue(RefreshDatabaseState::$lazilyRefreshed);
    }

    public function testDatabaseIsNotRefreshedWithoutInteraction(): void
    {
        $kernel = Double::for(KernelContract::class)->strict();
        $this->app->instance(KernelContract::class, $kernel);
        $kernel->expects('call')->never();

        $this->app->make('db')->getPdo();

        $this->assertSame(0, $this->refreshCount);
        $this->assertSame(0, $this->transactionCount);
        $this->assertSame(0, $this->afterRefreshCount);
        $this->assertFalse(RefreshDatabaseState::$lazilyRefreshed);
    }

    public function testNonDefaultConnectionTriggersRefresh(): void
    {
        $kernel = new ConsoleKernelSpy;
        $this->app->instance(KernelContract::class, $kernel);

        $this->app->make('db')->connection('testing2')->select('select 1');

        $this->assertSame([
            ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seed' => false]],
        ], $kernel->calls);
        $this->assertSame([null], $kernel->setArtisanCalls);
        $this->assertSame(1, $this->refreshCount);
        $this->assertSame(1, $this->transactionCount);
        $this->assertSame(1, $this->afterRefreshCount);
    }

    public function testRuntimeCoroutineOptOutRegistersLazyHooksImmediately(): void
    {
        $kernel = new ConsoleKernelSpy;
        $this->app->instance(KernelContract::class, $kernel);

        $this->app->make('config')->set('database.connections.optout', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $this->connectionsToTransact = ['optout'];
        $this->runTestsInCoroutine = false;

        $this->refreshDatabase();
        $this->app->make('db')->connection('optout')->select('select 1');
        $this->app->make('db')->connection('testing')->select('select 1');

        $this->assertSame([
            ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seed' => false]],
        ], $kernel->calls);
        $this->assertSame([null], $kernel->setArtisanCalls);
        $this->assertSame(1, $this->refreshCount);
        $this->assertSame(1, $this->afterRefreshCount);
        $this->assertTrue(RefreshDatabaseState::$lazilyRefreshed);
    }

    public function testRefreshFailureRestoresStateAndMockConsoleOutput(): void
    {
        $this->refreshFailure = new RuntimeException('Migration failed.');
        $this->mockConsoleOutput = true;

        try {
            $this->app->make('db')->select('select 1');
            $this->fail('Expected the refresh failure to be rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($this->refreshFailure, $exception);
            $this->assertFalse(RefreshDatabaseState::$lazilyRefreshed);
            $this->assertTrue($this->mockConsoleOutput);
            $this->assertSame(0, $this->transactionCount);
            $this->assertSame(0, $this->rollbackCount);
        }

        $this->refreshFailure = null;
        $this->app->instance(KernelContract::class, new ConsoleKernelSpy);
        $this->app->make('db')->connection('testing2')->select('select 1');
        $this->assertSame(1, $this->transactionCount);
    }

    public function testLazyTeardownRunsOnlyAfterSuccessfulRefresh(): void
    {
        $kernel = new ConsoleKernelSpy;
        $this->app->instance(KernelContract::class, $kernel);

        $this->tearDownLazilyRefreshDatabaseInCoroutine();

        $this->assertSame(0, $this->rollbackCount);

        $this->app->make('db')->select('select 1');
        $this->tearDownLazilyRefreshDatabaseInCoroutine();

        $this->assertSame([
            ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seed' => false]],
        ], $kernel->calls);
        $this->assertSame([null], $kernel->setArtisanCalls);
        $this->assertSame(1, $this->rollbackCount);

        RefreshDatabaseState::$lazilyRefreshed = false;
    }

    #[WithoutMigrationEvents]
    public function testMigrationQueriesAreNotDispatchedToTheTestMethod(): void
    {
        $database = $this->app->make('db');

        $this->app->instance(KernelContract::class, $kernel = new class($database) extends ConsoleKernelSpy {
            /**
             * Create a new console kernel spy.
             */
            public function __construct(protected DatabaseManager $database)
            {
            }

            /**
             * Run a query before calling the command.
             */
            public function call(string $command, array $parameters = [], ?OutputInterface $outputBuffer = null): int
            {
                $this->database->connection('testing')->select('select 2');

                return parent::call($command, $parameters, $outputBuffer);
            }
        });

        $queries = [];

        $database->listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->refreshDatabase();
        $database->connection('testing')->select('select 1');

        $this->assertSame(['select 1'], $queries);
        // The refresh state is shared across tests, so prove the migration ran here.
        $this->assertCount(1, $kernel->calls);
    }

    protected function refreshTestDatabase(): void
    {
        ++$this->refreshCount;

        if ($this->refreshFailure !== null) {
            throw $this->refreshFailure;
        }

        $this->baseRefreshTestDatabase();
    }

    protected function beginDatabaseTransactionWork(): void
    {
        ++$this->transactionCount;
    }

    protected function rollbackDatabaseTransactionWork(): void
    {
        ++$this->rollbackCount;
    }

    protected function afterRefreshingDatabase(): void
    {
        ++$this->afterRefreshCount;
    }
}
