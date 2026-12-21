<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Support\Env;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase as TestbenchTestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\SkippedTest;

use function array_key_exists;
use function getenv;
use function is_file;
use function putenv;
use function touch;

class ParallelDatabaseRequirementsTest extends TestCase
{
    /**
     * @param class-string<ParallelDatabaseRequirementsFixture> $fixtureClass
     */
    #[TestWith([ParallelSqliteRequirementsFixture::class, true])]
    #[TestWith([ParallelSqliteMigrationsFixture::class, true])]
    #[TestWith([ParallelSqliteReportingFixture::class, true])]
    #[TestWith([IndependentSqliteReportingFixture::class, false])]
    #[TestWith([ParallelPostgresMigrationsFixture::class, false, 'Requires pgsql to be configured for "sqlite" database connection'])]
    public function testWorkerDatabaseIsCreatedOnlyForMatchingRequirements(string $fixtureClass, bool $expectsWorkerDatabase, ?string $expectedSkip = null): void
    {
        $directory = ParallelTesting::tempDir('ParallelDatabaseRequirementsTest');
        $files = new Filesystem;
        $files->deleteDirectory($directory);
        $files->ensureDirectoryExists($directory);
        $database = $directory . '/database.sqlite';
        touch($database);

        $environment = [
            'TEST_TOKEN' => (string) (Env::get('TEST_TOKEN') ?? 'requirements'),
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $database,
        ];
        $previous = [];
        $previousWithoutDatabasesExists = array_key_exists('HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES', $_SERVER);
        $previousWithoutDatabases = $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] ?? null;
        unset($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES']);

        foreach ($environment as $name => $value) {
            $previous[$name] = [
                getenv($name),
                array_key_exists($name, $_SERVER),
                $_SERVER[$name] ?? null,
                array_key_exists($name, $_ENV),
                $_ENV[$name] ?? null,
            ];
            putenv("{$name}={$value}");
            $_SERVER[$name] = $_ENV[$name] = $value;
        }

        try {
            $fixture = new $fixtureClass('start');
            $fixtureClass::setUpBeforeClass();

            try {
                $skip = null;
                try {
                    $fixture->start();
                } catch (SkippedTest $exception) {
                    $skip = $exception->getMessage();
                } finally {
                    $fixture->finish();
                }

                $this->assertSame($expectedSkip, $skip);
                $this->assertSame($expectsWorkerDatabase, is_file($database . '_test_' . $environment['TEST_TOKEN']));
            } finally {
                $fixtureClass::tearDownAfterClass();
            }
        } finally {
            if ($previousWithoutDatabasesExists) {
                $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = $previousWithoutDatabases;
            } else {
                unset($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES']);
            }

            foreach ($previous as $name => [$processValue, $serverExists, $serverValue, $environmentExists, $environmentValue]) {
                $processValue === false ? putenv($name) : putenv("{$name}={$processValue}");

                if ($serverExists) {
                    $_SERVER[$name] = $serverValue;
                } else {
                    unset($_SERVER[$name]);
                }

                if ($environmentExists) {
                    $_ENV[$name] = $environmentValue;
                } else {
                    unset($_ENV[$name]);
                }
            }

            $files->deleteDirectory($directory);
        }
    }
}

abstract class ParallelDatabaseRequirementsFixture extends TestbenchTestCase
{
    /**
     * Start the database test lifecycle.
     */
    public function start(): void
    {
        $this->setUp();
    }

    /**
     * Finish the database test lifecycle.
     */
    public function finish(): void
    {
        $this->tearDown();
    }
}

#[RequiresDatabase('sqlite', '>=3.0.0')]
class ParallelSqliteRequirementsFixture extends ParallelDatabaseRequirementsFixture
{
}

#[RequiresDatabase('sqlite', '>=3.0.0')]
class ParallelSqliteMigrationsFixture extends ParallelDatabaseRequirementsFixture
{
    use DatabaseMigrations;
}

#[RequiresDatabase('pgsql')]
class ParallelPostgresMigrationsFixture extends ParallelDatabaseRequirementsFixture
{
    use DatabaseMigrations;
}

#[RequiresDatabase(['mysql', 'sqlite' => '>=3.0.0'], connection: 'reporting')]
class ParallelSqliteReportingFixture extends ParallelDatabaseRequirementsFixture
{
    /**
     * Point the reporting connection at the same worker database.
     */
    protected function defineEnvironment(Application $app): void
    {
        $config = $app->make('config');
        $config->set('database.connections.reporting', $config->array('database.connections.sqlite'));
    }
}

#[RequiresDatabase('sqlite', '>=3.0.0', connection: 'reporting')]
class IndependentSqliteReportingFixture extends ParallelDatabaseRequirementsFixture
{
    /**
     * Give the reporting connection its own in-memory database.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.connections.reporting', ['driver' => 'sqlite', 'database' => ':memory:']);
    }
}
