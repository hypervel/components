<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Console\OutputStyle;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConnectionScope;
use Hypervel\Database\Events\NoPendingMigrations;
use Hypervel\Database\Migrations\DatabaseMigrationRepository;
use Hypervel\Database\Migrations\MigrationTarget;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_values;
use function touch;

class DatabaseMigratorIntegrationTest extends TestCase
{
    use VerifiesDoubles;

    protected Migrator $migrator;

    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.default', 'sqlite');

        $app->make('config')->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $app->make('config')->set('database.connections.sqlite2', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $app->make('config')->set('database.connections.0', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $app->make('config')->set('database.connections.sqlite3', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $app->make('config')->set('database.connections.default', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
    }

    /**
     * Set up migration state in the test coroutine.
     */
    protected function setUpInCoroutine(): void
    {
        $databaseManager = $this->app->make('db');

        $this->migrator = new Migrator(
            $repository = new DatabaseMigrationRepository($databaseManager, 'migrations'),
            $databaseManager,
            new Filesystem,
            $this->app->make(MigrationTarget::class),
            $this->app->make(ConnectionScope::class),
            fn () => $this->app->make('events'),
        );

        $output = Double::for(OutputStyle::class)->strict();
        $output->allows('isVerbose')->returns(false);
        $output->allows('write');
        $output->allows('writeln');
        $output->allows('newLinesWritten');

        $this->migrator->setOutput($output);

        if (! $repository->repositoryExists()) {
            $repository->createRepository();
        }

        $repository2 = new DatabaseMigrationRepository($databaseManager, 'migrations');
        $repository2->setSource('sqlite2');

        if (! $repository2->repositoryExists()) {
            $repository2->createRepository();
        }

        $repository3 = new DatabaseMigrationRepository($databaseManager, 'migrations');
        $repository3->setSource('default');

        if (! $repository3->repositoryExists()) {
            $repository3->createRepository();
        }
    }

    public function testMigratorUsesItsOwnApplicationsCurrentDispatcher(): void
    {
        $migrator = $this->app->make('migrator');
        $events = new Dispatcher;
        $this->app->instance('events', $events);
        $method = null;
        $events->listen(NoPendingMigrations::class, static function (NoPendingMigrations $event) use (&$method): void {
            $method = $event->method;
        });

        $previous = Container::getInstance();
        Container::setInstance(new Container);
        try {
            $migrator->runPending([]);
        } finally {
            Container::setInstance($previous);
        }

        $this->assertSame('up', $method);
    }

    public function testBasicMigrationOfSingleFolder(): void
    {
        $ran = $this->migrator->run([__DIR__ . '/Fixtures/migrations/one']);

        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));

        $this->assertStringContainsString('users', $ran[0]);
        $this->assertStringContainsString('password_resets', $ran[1]);
    }

    #[TestWith(['migrate:refresh'])]
    #[TestWith(['migrate:fresh'])]
    public function testRefreshKeepsTheSelectedNumericConnection(string $command): void
    {
        $this->artisan($command, [
            '--database' => '0',
            '--path' => [__DIR__ . '/Fixtures/migrations/one'],
            '--realpath' => true,
        ])->assertExitCode(0);

        $this->assertFalse(DB::connection('sqlite')->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection('0')->getSchemaBuilder()->hasTable('users'));
    }

    public function testRefreshRejectsAnEmptyConnectionName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Supply a connection name for --database or omit the option.');

        (void) $this->artisan('migrate:refresh', ['--database' => '']);
    }

    public function testMigrationsDefaultConnectionCanBeChanged(): void
    {
        $ran = $this->migrator->usingConnection('sqlite2', function () {
            return $this->migrator->run([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqllite3']);
        });

        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $this->assertTrue(DB::connection('sqlite2')->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection('sqlite2')->getSchemaBuilder()->hasTable('password_resets'));
        $this->assertFalse(DB::connection('sqlite3')->getSchemaBuilder()->hasTable('users'));
        $this->assertFalse(DB::connection('sqlite3')->getSchemaBuilder()->hasTable('password_resets'));

        $this->assertTrue(Str::contains($ran[0], 'users'));
        $this->assertTrue(Str::contains($ran[1], 'password_resets'));
    }

    public function testMigrationsCanEachDefineConnection(): void
    {
        $ran = $this->migrator->run([__DIR__ . '/Fixtures/migrations/connection_configured']);

        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('failed_jobs'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('jobs'));
        $this->assertFalse(DB::connection('sqlite2')->getSchemaBuilder()->hasTable('failed_jobs'));
        $this->assertFalse(DB::connection('sqlite2')->getSchemaBuilder()->hasTable('jobs'));
        $this->assertTrue(DB::connection('sqlite3')->getSchemaBuilder()->hasTable('failed_jobs'));
        $this->assertTrue(DB::connection('sqlite3')->getSchemaBuilder()->hasTable('jobs'));

        $this->assertTrue(Str::contains($ran[0], 'failed_jobs'));
        $this->assertTrue(Str::contains($ran[1], 'jobs'));
    }

    public function testMigratorCannotChangeDefinedMigrationConnection(): void
    {
        $ran = $this->migrator->usingConnection('sqlite2', function () {
            return $this->migrator->run([__DIR__ . '/Fixtures/migrations/connection_configured']);
        });

        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('failed_jobs'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('jobs'));
        $this->assertFalse(DB::connection('sqlite2')->getSchemaBuilder()->hasTable('failed_jobs'));
        $this->assertFalse(DB::connection('sqlite2')->getSchemaBuilder()->hasTable('jobs'));
        $this->assertTrue(DB::connection('sqlite3')->getSchemaBuilder()->hasTable('failed_jobs'));
        $this->assertTrue(DB::connection('sqlite3')->getSchemaBuilder()->hasTable('jobs'));

        $this->assertTrue(Str::contains($ran[0], 'failed_jobs'));
        $this->assertTrue(Str::contains($ran[1], 'jobs'));
    }

    public function testMigrationsCanBeRolledBack(): void
    {
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one']);
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $rolledBack = $this->migrator->rollback([__DIR__ . '/Fixtures/migrations/one']);
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));

        $this->assertStringContainsString('password_resets', $rolledBack[0]);
        $this->assertStringContainsString('users', $rolledBack[1]);
    }

    public function testMigrationsCanBeResetUsingAnString(): void
    {
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one']);
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $rolledBack = $this->migrator->reset(__DIR__ . '/Fixtures/migrations/one');
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));

        $this->assertStringContainsString('password_resets', $rolledBack[0]);
        $this->assertStringContainsString('users', $rolledBack[1]);
    }

    public function testMigrationsCanBeResetUsingAnArray(): void
    {
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one']);
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $rolledBack = $this->migrator->reset([__DIR__ . '/Fixtures/migrations/one']);
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));

        $this->assertStringContainsString('password_resets', $rolledBack[0]);
        $this->assertStringContainsString('users', $rolledBack[1]);
    }

    public function testNoErrorIsThrownWhenNoOutstandingMigrationsExist(): void
    {
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one']);
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one']);
    }

    public function testNoErrorIsThrownWhenNothingToRollback(): void
    {
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one']);
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $this->migrator->rollback([__DIR__ . '/Fixtures/migrations/one']);
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $this->migrator->rollback([__DIR__ . '/Fixtures/migrations/one']);
    }

    public function testMigrationsCanRunAcrossMultiplePaths(): void
    {
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one', __DIR__ . '/Fixtures/migrations/two']);
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('flights'));
    }

    public function testMigrationsCanBeRolledBackAcrossMultiplePaths(): void
    {
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one', __DIR__ . '/Fixtures/migrations/two']);
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('flights'));
        $this->migrator->rollback([__DIR__ . '/Fixtures/migrations/one', __DIR__ . '/Fixtures/migrations/two']);
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('flights'));
    }

    public function testMigrationsCanBeResetAcrossMultiplePaths(): void
    {
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one', __DIR__ . '/Fixtures/migrations/two']);
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('flights'));
        $this->migrator->reset([__DIR__ . '/Fixtures/migrations/one', __DIR__ . '/Fixtures/migrations/two']);
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('users'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('password_resets'));
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('flights'));
    }

    public function testMigrationsCanBeProperlySortedAcrossMultiplePaths(): void
    {
        $paths = [__DIR__ . '/Fixtures/migrations/multi_path/vendor', __DIR__ . '/Fixtures/migrations/multi_path/app'];

        $migrationsFilesFullPaths = array_values($this->migrator->getMigrationFiles($paths));

        $expected = [
            __DIR__ . '/Fixtures/migrations/multi_path/app/2016_01_01_000000_create_users_table.php', // This file was not created on the "vendor" directory on purpose
            __DIR__ . '/Fixtures/migrations/multi_path/vendor/2016_01_01_200000_create_flights_table.php', // This file was not created on the "app" directory on purpose
            __DIR__ . '/Fixtures/migrations/multi_path/app/2019_08_08_000001_rename_table_one.php',
            __DIR__ . '/Fixtures/migrations/multi_path/app/2019_08_08_000002_rename_table_two.php',
            __DIR__ . '/Fixtures/migrations/multi_path/app/2019_08_08_000003_rename_table_three.php',
            __DIR__ . '/Fixtures/migrations/multi_path/app/2019_08_08_000004_rename_table_four.php',
            __DIR__ . '/Fixtures/migrations/multi_path/app/2019_08_08_000005_create_table_one.php',
            __DIR__ . '/Fixtures/migrations/multi_path/app/2019_08_08_000006_create_table_two.php',
            __DIR__ . '/Fixtures/migrations/multi_path/vendor/2019_08_08_000007_create_table_three.php', // This file was not created on the "app" directory on purpose
            __DIR__ . '/Fixtures/migrations/multi_path/app/2019_08_08_000008_create_table_four.php',
        ];

        $this->assertEquals($expected, $migrationsFilesFullPaths);
    }

    public function testMigrationDiscoveryReportsAnUnreadablePattern(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('glob')->with('missing/*_*.php')->returns(false);
        $migrator = new Migrator(
            $this->migrator->getRepository(),
            $this->app->make('db'),
            $files,
            $this->app->make(MigrationTarget::class),
            $this->app->make(ConnectionScope::class),
            fn () => $this->app->make('events'),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read files matching [missing/*_*.php].');

        $migrator->getMigrationFiles('missing');
    }

    public function testMigrationDiscoveryDistinguishesLiteralDirectoriesFromPatterns(): void
    {
        $root = ParallelTesting::tempDir('migration-glob');
        $filesystem = new Filesystem;
        $literal = $root . '/project [a]';
        $other = $root . '/project a';
        $filename = '2026_01_01_000000_example.php';

        try {
            foreach ([$literal, $other] as $directory) {
                $filesystem->ensureDirectoryExists($directory);
                touch($directory . '/' . $filename);
            }

            $this->assertSame([$literal . '/' . $filename], array_values($this->migrator->getMigrationFiles($literal)));
            $this->assertSame([$other . '/' . $filename], array_values($this->migrator->getMigrationFiles($root . '/project ?')));
        } finally {
            $filesystem->deleteDirectory($root);
        }
    }

    public function testConnectionPriorToMigrationIsNotChangedAfterMigration(): void
    {
        $this->migrator->setConnection('default');
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqlite2']);
        $this->assertSame('default', $this->migrator->getConnection());
    }

    public function testConnectionPriorToMigrationIsNotChangedAfterRollback(): void
    {
        $this->migrator->setConnection('default');
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqlite2']);
        $this->migrator->rollback([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqlite2']);
        $this->assertSame('default', $this->migrator->getConnection());
    }

    public function testConnectionPriorToMigrationIsNotChangedWhenNoOutstandingMigrationsExist(): void
    {
        $this->migrator->setConnection('default');
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqlite2']);
        $this->migrator->setConnection('default');
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqlite2']);
        $this->assertSame('default', $this->migrator->getConnection());
    }

    public function testConnectionPriorToMigrationIsNotChangedWhenNothingToRollback(): void
    {
        $this->migrator->setConnection('default');
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqlite2']);
        $this->migrator->rollback([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqlite2']);
        $this->migrator->rollback([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqlite2']);
        $this->assertSame('default', $this->migrator->getConnection());
    }

    public function testConnectionPriorToMigrationIsNotChangedAfterMigrateReset(): void
    {
        $this->migrator->setConnection('default');
        $this->migrator->run([__DIR__ . '/Fixtures/migrations/one'], ['database' => 'sqlite2']);
        $this->migrator->usingConnection('sqlite2', function () {
            $this->migrator->reset([__DIR__ . '/Fixtures/migrations/one']);
        });
        $this->assertSame('default', $this->migrator->getConnection());
    }
}
