<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Testbench\Fixtures\InteractsWithParallelTestingEnvironment;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Override;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

use function touch;

class ParallelTestingDatabaseTest extends TestCase
{
    use InteractsWithParallelTestingEnvironment;
    use VerifiesDoubles;

    #[Override]
    protected function setUp(): void
    {
        $this->setUpParallelTestingSqliteFile('ParallelTestingDatabaseTest');

        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->tearDownParallelTestingSqliteFile();
        }
    }

    #[Override]
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('database.connections.file', [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
        ]);

        $this->usesParallelTestingDatabase($app, 'file');
        $this->usesParallelTestingDatabase($app, 'testing');
    }

    #[Test]
    public function itUsesADatabaseForEachParallelTestingProcess(): void
    {
        $this->assertSame("{$this->databasePath}_test_9999", config('database.connections.file.database'));
        $this->assertFileExists("{$this->databasePath}_test_9999");

        Schema::connection('file')->create('users', static function (Blueprint $table): void {
            $table->id();
        });

        $this->assertTrue(Schema::connection('file')->hasTable('users'));
    }

    #[Test]
    public function itOnlyRecreatesTheDatabaseOnceForEachParallelTestingProcess(): void
    {
        Schema::connection('file')->create('users', static function (Blueprint $table): void {
            $table->id();
        });

        $this->refreshApplication();

        $this->assertSame("{$this->databasePath}_test_9999", config('database.connections.file.database'));
        $this->assertTrue(Schema::connection('file')->hasTable('users'));
    }

    #[Test]
    public function itIgnoresInMemoryDatabases(): void
    {
        $this->assertSame(':memory:', config('database.connections.testing.database'));
    }

    #[Test]
    public function itResetsAnUnsuffixedReplacementDefaultDatabaseOnFirstUse(): void
    {
        $replacementBase = $this->temporaryDirectory . '/replacement.sqlite';
        $replacementWorker = "{$replacementBase}_test_9999";
        touch($replacementBase);
        touch($replacementWorker);

        config([
            'database.connections.stale_seed' => [
                'driver' => 'sqlite',
                'database' => $replacementWorker,
                'prefix' => '',
            ],
        ]);
        Schema::connection('stale_seed')->create('stale_items', static function (Blueprint $table): void {
            $table->id();
        });
        DB::purge('stale_seed');

        config([
            'database.default' => 'replacement',
            'database.connections.replacement' => [
                'driver' => 'sqlite',
                'database' => $replacementBase,
                'prefix' => '',
            ],
        ]);
        DB::purge('replacement');

        $this->usesParallelTestingDatabase($this->app);

        $this->assertSame($replacementWorker, config('database.connections.replacement.database'));
        $this->assertFalse(Schema::connection('replacement')->hasTable('stale_items'));
    }

    #[Test]
    public function itIdentifiesWriteEndpointsAndIsolatesSecondaryServersFromTheDefaultDatabase(): void
    {
        $originalDb = $this->app->make('db');
        $db = Double::for(DatabaseManager::class)->strict();
        $recreatedSchema = Double::for(Builder::class)->strict();
        $recreatedConnection = Double::for(Connection::class)->strict();
        $pooledSchema = Double::for(Builder::class)->strict();
        $pooledConnection = Double::for(Connection::class)->strict();

        $recreatedConnection->allows('getSchemaBuilder')->returns($recreatedSchema);
        $pooledConnection->allows('getSchemaBuilder')->returns($pooledSchema);
        $db->allows('purge');

        // Separate split write hosts share no identity, while a plain host (with an ignored nested
        // write block because read is unset) shares its identity with an equivalent split writer.
        $db->expects('connection')->with('write_a')->times(1)->returns($recreatedConnection);
        $db->expects('connection')->with('write_b')->times(1)->returns($recreatedConnection);
        $db->expects('connection')->with('plain_a')->never();
        // A secondary connection on another host with the same database name as default is recreated.
        $db->expects('connection')->with('secondary_other_host')->times(1)->returns($recreatedConnection);
        // A pooled connection routing migrations to the default preserves the default worker database.
        $db->expects('connection')->with('pgsql-pooled')->times(1)->returns($pooledConnection);

        $recreatedSchema->expects('dropDatabaseIfExists')->with('app_test_9999')->times(3);
        $recreatedSchema->expects('createDatabase')->with('app_test_9999')->times(3);
        $pooledSchema->expects('hasTable')->with('__parallel_check')->times(1)->returns(true);

        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'host' => '10.0.0.1',
                'port' => 5432,
                'database' => 'app_test_9999',
            ],
            'database.connections.pgsql-pooled' => [
                'driver' => 'pgsql',
                'host' => '10.0.0.1',
                'port' => 6432,
                'database' => 'app',
                'migrations_connection' => 'pgsql',
            ],
            'database.connections.secondary_other_host' => [
                'driver' => 'pgsql',
                'host' => '10.0.0.2',
                'port' => 5432,
                'database' => 'app',
            ],
            'database.connections.write_a' => [
                'driver' => 'mysql',
                'database' => 'app',
                'read' => ['host' => '10.0.1.10'],
                'write' => ['host' => '10.0.1.1'],
            ],
            'database.connections.plain_a' => [
                'driver' => 'mysql',
                'host' => '10.0.1.1',
                'database' => 'app',
                'write' => ['host' => '10.0.1.99'],
            ],
            'database.connections.write_b' => [
                'driver' => 'mysql',
                'database' => 'app',
                'read' => ['host' => '10.0.1.20'],
                'write' => ['host' => '10.0.1.2'],
            ],
        ]);

        $this->app->instance('db', $db);

        try {
            $this->usesParallelTestingDatabase($this->app, 'write_a');
            $this->usesParallelTestingDatabase($this->app, 'plain_a');
            $this->usesParallelTestingDatabase($this->app, 'write_b');
            $this->usesParallelTestingDatabase($this->app, 'secondary_other_host');
            $this->usesParallelTestingDatabase($this->app, 'pgsql-pooled');

            $this->assertSame('app_test_9999', config('database.connections.write_a.database'));
            $this->assertSame('app_test_9999', config('database.connections.plain_a.database'));
            $this->assertSame('app_test_9999', config('database.connections.write_b.database'));
            $this->assertSame('app_test_9999', config('database.connections.secondary_other_host.database'));
            $this->assertSame('app_test_9999', config('database.connections.pgsql-pooled.database'));
        } finally {
            $this->app->instance('db', $originalDb);
        }
    }

    #[Test]
    public function itRejectsPostgresConnectViaDatabaseOverrides(): void
    {
        config([
            'database.connections.aliased' => [
                'driver' => 'pgsql',
                'host' => '10.0.0.1',
                'database' => 'reporting',
                'connect_via_database' => 'reporting_pool',
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'PostgreSQL connections using connect_via_database cannot be automatically managed during parallel testing. '
            . 'Remove connect_via_database or run with --without-databases.'
        );

        $this->usesParallelTestingDatabase($this->app, 'aliased');
    }

    #[Test]
    public function itRestoresTheWorkerConfigurationWhenIndependentDatabaseCreationFails(): void
    {
        $originalDb = $this->app->make('db');
        $failure = new RuntimeException('Access denied for CREATE DATABASE.');
        $db = Double::for(DatabaseManager::class)->strict();
        $schema = Double::for(Builder::class)->strict();
        $connection = Double::for(Connection::class)->strict();

        $connection->allows('getSchemaBuilder')->returns($schema);
        $db->expects('connection')->with('secondary')->times(2)->returns($connection);
        $db->expects('purge')->with('secondary')->times(4);

        $createCalls = 0;
        $schema->expects('dropDatabaseIfExists')->with('app_test_9999')->times(2)->returns(true);
        $schema->expects('createDatabase')->with('app_test_9999')->times(2)->resolves(static function () use (&$createCalls, $failure): bool {
            ++$createCalls;

            if ($createCalls === 1) {
                throw $failure;
            }

            return true;
        });

        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'host' => '10.0.0.1',
                'port' => 5432,
                'database' => 'app_test_9999',
            ],
            'database.connections.secondary' => [
                'driver' => 'pgsql',
                'host' => '10.0.0.2',
                'port' => 5432,
                'database' => 'app_test_9999',
            ],
        ]);

        $this->app->instance('db', $db);
        $caught = null;

        try {
            try {
                $this->usesParallelTestingDatabase($this->app, 'secondary');
            } catch (RuntimeException $exception) {
                $caught = $exception;
            }

            $this->assertSame($failure, $caught);
            $this->assertSame('app_test_9999', config('database.connections.secondary.database'));

            $this->usesParallelTestingDatabase($this->app, 'secondary');

            $this->assertSame('app_test_9999', config('database.connections.secondary.database'));
        } finally {
            $this->app->instance('db', $originalDb);
        }
    }
}
