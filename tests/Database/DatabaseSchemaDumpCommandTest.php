<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Console\DumpCommand;
use Hypervel\Database\Events\MigrationsPruned;
use Hypervel\Database\Events\SchemaDumped;
use Hypervel\Database\Schema\SchemaState;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function dirname;
use function is_dir;
use function symlink;

class DatabaseSchemaDumpCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testDumpCommandExitsWhenProhibited(): void
    {
        $path = database_path('schema/prohibited-dump.sql');

        $this->beforeApplicationDestroyed(fn () => $this->app->make('files')->delete($path));

        $this->assertDirectoryExists(database_path('migrations'));

        DumpCommand::prohibit();

        $this->artisan('schema:dump', ['--path' => $path, '--prune' => true])
            ->assertOutputContains('This command is prohibited from running in this environment.')
            ->assertFailed();

        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryExists(database_path('migrations'));
    }

    public function testABlankPathWritesNoDumpAndPrunesNoMigrations(): void
    {
        $this->assertDirectoryExists(database_path('migrations'));

        $this->artisan('schema:dump', ['--path' => '', '--prune' => true])
            ->assertOutputContains('The --path option requires a value.')
            ->assertFailed();

        $this->assertDirectoryDoesNotExist(database_path('schema'));
        $this->assertDirectoryExists(database_path('migrations'));
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('connectionSelectionProvider')]
    public function testDumpUsesAndIsNamedAfterTheMigrationConnection(array $options): void
    {
        $schemaPath = database_path('schema');

        if (! is_dir($schemaPath)) {
            $this->beforeApplicationDestroyed(fn () => $this->app->make('files')->deleteDirectory($schemaPath));
        }

        config([
            'database.default' => 'pgsql-pooled',
            'database.connections.pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
            'database.connections.pgsql' => ['driver' => 'pgsql'],
        ]);

        $connection = Double::for(Connection::class)->strict();
        $state = Double::for(SchemaState::class)->strict();
        $connection->allows('getName')->returns('pgsql');
        $connection->allows('getSchemaState')->returns($state);
        $state->allows('withMigrationTable');
        $state->allows('handleOutputUsing');
        $state->expects('dump')->with(Argument::same($connection), database_path('schema/pgsql-schema.sql'));

        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connections->expects('connection')->with('pgsql')->returns($connection);
        $this->app->instance(ConnectionResolverInterface::class, $connections);

        $this->artisan('schema:dump', $options)->assertSuccessful();
    }

    /**
     * Provide the default and explicit selection of a connection that routes its migrations elsewhere.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function connectionSelectionProvider(): iterable
    {
        yield 'default connection' => [[]];
        yield 'explicit connection' => [['--database' => 'pgsql-pooled']];
    }

    public function testPruneFailsWithoutAnnouncingItWhenTheMigrationsAreStillThere(): void
    {
        $migrations = $this->useTemporaryDatabasePath() . '/migrations';
        (new Filesystem)->ensureDirectoryExists($migrations);

        $files = Double::for(new Filesystem)->passthru();
        $files->expects('deleteDirectory')->with($migrations)->returns(false);
        $this->app->instance('files', $files);

        $pruned = false;
        $this->app->make('events')->listen(MigrationsPruned::class, function () use (&$pruned): void {
            $pruned = true;
        });

        $this->artisan('schema:dump', ['--prune' => true])
            ->assertOutputContains("The schema was dumped, but the migrations in [{$migrations}] could not be removed.")
            ->assertOutputMissing('pruned successfully')
            ->assertFailed();

        $this->assertFalse($pruned);
    }

    #[TestWith(['migrations/schema.sql', true])]
    #[TestWith(['migrations/new/schema.sql', true])]
    #[TestWith(['migrations/schema.sql', false])]
    #[TestWith(['schema/linked.sql', true])]
    public function testPruneRejectsADumpPathInsideTheMigrationsItRemoves(string $dump, bool $migrationsExist): void
    {
        $database = $this->useTemporaryDatabasePath();
        $files = new Filesystem;
        $migration = $database . '/migrations/2026_01_01_000000_create_notes_table.php';

        if ($migrationsExist) {
            $files->ensureDirectoryExists(dirname($migration));
            $files->put($migration, '<?php');

            // A dump path outside the migrations can still be a link to a file inside them.
            $files->ensureDirectoryExists($database . '/schema');
            symlink($migration, $database . '/schema/linked.sql');
        }

        $dumped = false;
        $this->app->make('events')->listen(SchemaDumped::class, function () use (&$dumped): void {
            $dumped = true;
        });

        $this->artisan('schema:dump', ['--path' => "{$database}/{$dump}", '--prune' => true])
            ->assertOutputContains("is inside [{$database}/migrations], which --prune removes.")
            ->assertFailed();

        $this->assertFalse($dumped);
        $this->assertSame($migrationsExist ? '<?php' : null, $files->exists($migration) ? $files->get($migration) : null);
    }

    public function testPruneSucceedsWhenThereAreNoMigrationsToRemove(): void
    {
        $this->useTemporaryDatabasePath();

        $this->artisan('schema:dump', ['--prune' => true])
            ->assertOutputContains('Database schema dumped and pruned successfully.')
            ->assertSuccessful();
    }

    /**
     * Point the application at an empty database directory and a connection whose dump writes nothing.
     */
    private function useTemporaryDatabasePath(): string
    {
        $database = ParallelTesting::tempDir('DatabaseSchemaDumpCommandTest');

        (new Filesystem)->deleteDirectory($database);
        $this->beforeApplicationDestroyed(static fn () => (new Filesystem)->deleteDirectory($database));
        $this->app->useDatabasePath($database);

        $connection = Double::for(Connection::class)->strict();
        $state = Double::for(SchemaState::class)->strict();
        $connection->allows('getName')->returns('testing');
        $connection->allows('getSchemaState')->returns($state);
        $state->allows('withMigrationTable');
        $state->allows('handleOutputUsing');
        $state->allows('dump');

        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connections->allows('connection')->returns($connection);
        $this->app->instance(ConnectionResolverInterface::class, $connections);

        return $database;
    }
}
