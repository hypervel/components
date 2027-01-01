<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Console\Migrations\FreshCommand;
use Hypervel\Database\Events\DatabaseRefreshed;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Database\SQLiteDatabaseDoesNotExistException;
use Hypervel\Foundation\Application;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function count;
use function sys_get_temp_dir;

class DatabaseMigrationFreshCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testFreshWipesEveryPreExistingTargetThenMigratesDispatchesAndSeeds(): void
    {
        $app = $this->makeApplication();
        $dispatcher = $app->instance(Dispatcher::class, Double::for(Dispatcher::class)->strict());
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $this->expectPreExistingMigrationTargets($migrator, ['sqlite', 'analytics'], registeredPaths: ['/registered']);
        $operations = [];

        $command->expects($this->exactly(2))->method('callSilent')->willReturnCallback(
            function (string $name, array $arguments) use (&$operations): int {
                $this->assertSame('db:wipe', $name);
                $connection = count($operations) === 0 ? 'sqlite' : 'analytics';
                $this->assertSame([
                    '--database' => $connection,
                    '--drop-views' => true,
                    '--drop-types' => true,
                    '--force' => true,
                ], $arguments);
                $operations[] = "wipe:{$connection}";

                return 0;
            }
        );
        $command->expects($this->exactly(2))->method('call')->willReturnCallback(
            function (string $name, array $arguments) use (&$operations): int {
                if ($name === 'migrate') {
                    $this->assertSame([
                        '--database' => 'sqlite',
                        '--force' => true,
                    ], $arguments);
                    $operations[] = 'migrate';

                    return 0;
                }

                $this->assertSame('db:seed', $name);
                $this->assertSame([
                    '--database' => 'sqlite',
                    '--class' => 'Database\Seeders\CustomSeeder',
                    '--force' => true,
                ], $arguments);
                $operations[] = 'seed';

                return 0;
            }
        );
        $dispatcher->allows('hasListeners')->with(Argument::not(DatabaseRefreshed::class))->returns(false);
        $dispatcher->expects('hasListeners')->with(DatabaseRefreshed::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::type(DatabaseRefreshed::class))->resolves(
            function (DatabaseRefreshed $event) use (&$operations): void {
                $this->assertSame('sqlite', $event->database);
                $this->assertTrue($event->seeding);
                $operations[] = 'event';
            }
        );

        $code = $this->runCommand($command, [
            '--database' => 'sqlite',
            '--drop-views' => true,
            '--drop-types' => true,
            '--seed' => true,
            '--seeder' => 'Database\Seeders\CustomSeeder',
        ]);

        $this->assertSame(0, $code);
        $this->assertSame(['wipe:sqlite', 'wipe:analytics', 'migrate', 'event', 'seed'], $operations);
    }

    public function testReachableDatabaseWithoutMigrationRepositoryIsStillWiped(): void
    {
        $app = $this->makeApplication();
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $this->expectPreExistingMigrationTargets($migrator, ['sqlite'], repositoryExists: false);
        $command->expects($this->once())->method('callSilent')->with('db:wipe', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->willReturn(0);
        $command->expects($this->once())->method('call')->with('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->willReturn(0);

        $this->assertSame(0, $this->runCommand($command, ['--database' => 'sqlite']));
    }

    public function testSchemaOnlyWipesOnlyTheConnectionThatLoadsTheDump(): void
    {
        $app = $this->makeApplication();
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        // No migration file is read, so a database declared only by migrations is neither wiped nor created.
        $this->expectPreExistingMigrationTargets($migrator, ['sqlite'], discoveredPaths: []);
        $command->expects($this->once())->method('callSilent')->with('db:wipe', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->willReturn(0);
        $command->expects($this->once())->method('call')->with('migrate', [
            '--database' => 'sqlite',
            '--schema-path' => __DIR__ . '/Fixtures/schema.sql',
            '--schema-only' => true,
            '--force' => true,
        ])->willReturn(0);

        $this->assertSame(0, $this->runCommand($command, [
            '--database' => 'sqlite',
            '--schema-path' => __DIR__ . '/Fixtures/schema.sql',
            '--schema-only' => true,
        ]));
    }

    public function testSchemaOnlyLoadsTheDumpNamedAfterTheMigrationConnection(): void
    {
        $app = $this->makeApplication();
        $app->useDatabasePath(__DIR__ . '/Fixtures');
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        // As schema:dump does, the dump is named after the requested connection without its role, whatever connection a migration resolver returns.
        $migrator->expects('paths')->returns([]);
        $migrator->expects('getMigrationConnections')->with([], 'alternate::write')->returns(['alternate::write']);
        $migrator->expects('usingConnection')->resolves(fn ($name, $callback) => $callback());
        $migrator->expects('repositoryExists')->returns(true);
        $migrator->expects('resolveConnection')->never();
        $command->expects($this->once())->method('callSilent')->with('db:wipe', [
            '--database' => 'alternate::write',
            '--force' => true,
        ])->willReturn(0);
        $command->expects($this->once())->method('call')->with('migrate', [
            '--database' => 'alternate::write',
            '--schema-path' => __DIR__ . '/Fixtures/schema/alternate-schema.sql',
            '--schema-only' => true,
            '--force' => true,
        ])->willReturn(0);

        $this->assertSame(0, $this->runCommand($command, ['--database' => 'alternate::write', '--schema-only' => true]));
    }

    #[TestWith([[], 'other-schema.sql'], 'default dump')]
    #[TestWith([['--schema-path' => '0'], '[0'], 'a dump path of zero is not the default')]
    public function testSchemaOnlyChangesNoDatabaseWhenTheDumpIsMissing(array $input, string $expectedDump): void
    {
        $app = $this->makeApplication();
        $app->useDatabasePath(__DIR__ . '/Fixtures');
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $migrator->expects('paths')->returns([]);
        $migrator->expects('getMigrationConnections')->with([], 'other')->returns(['other']);
        $migrator->expects('usingConnection')->never();
        $migrator->expects('repositoryExists')->never();
        $command->expects($this->never())->method('callSilent');
        $command->expects($this->never())->method('call');
        $output = new BufferedOutput;

        $this->assertSame(1, $this->runCommand($command, $input + ['--database' => 'other', '--schema-only' => true], $output));
        $this->assertStringContainsString($expectedDump . '] does not exist.', $output->fetch());
    }

    public function testMissingTargetIsCreatedAndVerifiedButNeverWiped(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'hypervel-sqlite-');
        unlink($path);
        $app = $this->makeApplication();
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $paths = [__DIR__ . DIRECTORY_SEPARATOR . 'migrations'];
        $currentConnection = null;
        $analyticsInspections = 0;

        $migrator->expects('paths')->returns([]);
        $migrator->expects('getMigrationConnections')->with($paths, 'sqlite')->returns(['sqlite', 'analytics']);
        $migrator->expects('usingConnection')->times(3)->resolves(
            function ($name, $callback) use (&$currentConnection) {
                $currentConnection = $name;

                try {
                    return $callback();
                } finally {
                    $currentConnection = null;
                }
            }
        );
        $migrator->expects('repositoryExists')->times(3)->resolves(
            function () use (&$currentConnection, &$analyticsInspections, $path): bool {
                if ($currentConnection === 'analytics') {
                    ++$analyticsInspections;

                    if ($analyticsInspections === 1) {
                        throw new SQLiteDatabaseDoesNotExistException($path);
                    }

                    $this->assertFileExists($path);
                }

                return true;
            }
        );
        $command->expects($this->once())->method('callSilent')->with('db:wipe', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->willReturnCallback(function () use ($path, &$analyticsInspections): int {
            $this->assertFileExists($path);
            $this->assertSame(2, $analyticsInspections);

            return 0;
        });
        $command->expects($this->once())->method('call')->with('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->willReturn(0);
        $output = new BufferedOutput;

        try {
            $this->assertSame(0, $this->runCommand($command, ['--database' => 'sqlite'], $output));
            $content = $output->fetch();
            $this->assertStringContainsString('will be wiped', $content);
            $this->assertStringContainsString('will be created', $content);
            $this->assertStringContainsString('sqlite', $content);
            $this->assertStringContainsString('analytics', $content);
            $this->assertFileExists($path);
        } finally {
            @unlink($path);
        }
    }

    public function testDecliningProductionConfirmationCreatesAndWipesNothing(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'hypervel-sqlite-');
        unlink($path);
        $app = $this->makeApplication('production');
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $paths = [__DIR__ . DIRECTORY_SEPARATOR . 'migrations'];
        $inspection = 0;
        $migrator->expects('paths')->returns([]);
        $migrator->expects('getMigrationConnections')->with($paths, 'sqlite')->returns(['sqlite', 'analytics']);
        $migrator->expects('usingConnection')->times(2)->resolves(function ($name, $callback) {
            return $callback();
        });
        $migrator->expects('repositoryExists')->times(2)->resolves(
            function () use (&$inspection, $path): bool {
                if (++$inspection === 2) {
                    throw new SQLiteDatabaseDoesNotExistException($path);
                }

                return true;
            }
        );
        $command->expects($this->never())->method('callSilent');
        $command->expects($this->never())->method('call');

        try {
            $this->assertSame(1, $this->runCommand($command, ['--database' => 'sqlite']));
            $this->assertFileDoesNotExist($path);
        } finally {
            @unlink($path);
        }
    }

    public function testCreationFailurePreventsEveryWipeAndMigration(): void
    {
        $path = '/missing/database.sqlite';
        $app = $this->makeApplication();
        $command = $this->getMockBuilder(TestableFreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->creationFailure = $failure = new RuntimeException('create failed');
        $command->setHypervel($app);
        $paths = [__DIR__ . DIRECTORY_SEPARATOR . 'migrations'];
        $inspection = 0;
        $migrator->expects('paths')->returns([]);
        $migrator->expects('getMigrationConnections')->with($paths, 'sqlite')->returns(['sqlite', 'analytics']);
        $migrator->expects('usingConnection')->times(2)->resolves(function ($name, $callback) {
            return $callback();
        });
        $migrator->expects('repositoryExists')->times(2)->resolves(
            function () use (&$inspection, $path): bool {
                if (++$inspection === 2) {
                    throw new SQLiteDatabaseDoesNotExistException($path);
                }

                return true;
            }
        );
        $command->expects($this->never())->method('callSilent');
        $command->expects($this->never())->method('call');
        $caught = null;

        try {
            $this->runCommand($command, ['--database' => 'sqlite']);
        } catch (RuntimeException $throwable) {
            $caught = $throwable;
        }

        $this->assertSame($failure, $caught);
    }

    public function testWipeFailureAbortsBeforeMigration(): void
    {
        $app = $this->makeApplication();
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $this->expectPreExistingMigrationTargets($migrator, ['analytics']);
        $command->expects($this->once())->method('callSilent')->willReturn(1);
        $command->expects($this->never())->method('call');
        $caught = null;

        try {
            $this->runCommand($command, ['--database' => 'sqlite']);
        } catch (RuntimeException $throwable) {
            $caught = $throwable;
        }

        $this->assertSame('Database wipe failed for connection [analytics].', $caught?->getMessage());
    }

    public function testMigrationFailureAbortsBeforeEventAndSeeding(): void
    {
        $app = $this->makeApplication();
        $dispatcher = $app->instance(Dispatcher::class, Double::for(Dispatcher::class)->strict());
        $dispatcher->allows('hasListeners')->resolves(static fn (string $event): bool => $event === DatabaseRefreshed::class);
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $this->expectPreExistingMigrationTargets($migrator, ['sqlite']);
        $command->expects($this->once())->method('callSilent')->willReturn(0);
        $command->expects($this->once())->method('call')->with('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->willReturn(1);
        $dispatcher->expects('dispatch')->never();
        $caught = null;

        try {
            $this->runCommand($command, ['--database' => 'sqlite', '--seed' => true]);
        } catch (RuntimeException $throwable) {
            $caught = $throwable;
        }

        $this->assertSame('Migration command failed while refreshing the databases.', $caught?->getMessage());
    }

    public function testSeedFailureOccursAfterDatabaseRefreshedEventAndFailsTheCommand(): void
    {
        $app = $this->makeApplication();
        $dispatcher = $app->instance(Dispatcher::class, Double::for(Dispatcher::class)->strict());
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $this->expectPreExistingMigrationTargets($migrator, ['sqlite']);
        $operations = [];
        $command->expects($this->once())->method('callSilent')->willReturn(0);
        $command->expects($this->exactly(2))->method('call')->willReturnCallback(
            function (string $name) use (&$operations): int {
                $operations[] = $name;

                return $name === 'migrate' ? 0 : 1;
            }
        );
        $dispatcher->allows('hasListeners')->with(Argument::not(DatabaseRefreshed::class))->returns(false);
        $dispatcher->expects('hasListeners')->with(DatabaseRefreshed::class)->returns(true);
        $dispatcher->expects('dispatch')->resolves(function () use (&$operations): void {
            $operations[] = 'event';
        });
        $caught = null;

        try {
            $this->runCommand($command, ['--database' => 'sqlite', '--seed' => true]);
        } catch (RuntimeException $throwable) {
            $caught = $throwable;
        }

        $this->assertSame('Database seeding failed after the databases were refreshed.', $caught?->getMessage());
        $this->assertSame(['migrate', 'event', 'db:seed'], $operations);
    }

    public function testUnclassifiedInspectionFailurePropagatesBeforeMutation(): void
    {
        $app = $this->makeApplication();
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $paths = [__DIR__ . DIRECTORY_SEPARATOR . 'migrations'];
        $failure = new RuntimeException('Authentication failed.');
        $migrator->expects('paths')->returns([]);
        $migrator->expects('getMigrationConnections')->with($paths, 'sqlite')->returns(['sqlite']);
        $migrator->expects('usingConnection')->resolves(function ($name, $callback) {
            return $callback();
        });
        $migrator->expects('repositoryExists')->throws($failure);
        $command->expects($this->never())->method('callSilent');
        $command->expects($this->never())->method('call');
        $caught = null;

        try {
            $this->runCommand($command, ['--database' => 'sqlite']);
        } catch (RuntimeException $throwable) {
            $caught = $throwable;
        }

        $this->assertSame($failure, $caught);
    }

    #[DataProvider('migrationPathProvider')]
    public function testFreshUsesTheSamePathOptionsForDiscoveryAndNestedMigrate(
        array $input,
        array $discoveryPaths,
        array $migrateArguments,
    ): void {
        $app = $this->makeApplication();
        $command = $this->getMockBuilder(FreshCommand::class)
            ->onlyMethods(['call', 'callSilent'])
            ->setConstructorArgs([$migrator = Double::for(Migrator::class)->strict()])
            ->getMock();
        $command->setHypervel($app);
        $migrator->expects('paths')->never();
        $migrator->expects('getMigrationConnections')->with($discoveryPaths, 'sqlite')->returns(['sqlite']);
        $migrator->expects('usingConnection')->resolves(function ($name, $callback) {
            return $callback();
        });
        $migrator->expects('repositoryExists')->returns(true);
        $command->expects($this->once())->method('callSilent')->willReturn(0);
        $command->expects($this->once())->method('call')->with('migrate', $migrateArguments)->willReturn(0);

        $this->assertSame(0, $this->runCommand($command, ['--database' => 'sqlite', ...$input]));
    }

    public static function migrationPathProvider(): array
    {
        return [
            'relative path' => [
                ['--path' => ['custom/migrations']],
                [__DIR__ . '/custom/migrations'],
                [
                    '--database' => 'sqlite',
                    '--path' => ['custom/migrations'],
                    '--force' => true,
                ],
            ],
            'real path' => [
                ['--path' => ['/absolute/migrations'], '--realpath' => true],
                ['/absolute/migrations'],
                [
                    '--database' => 'sqlite',
                    '--path' => ['/absolute/migrations'],
                    '--realpath' => true,
                    '--force' => true,
                ],
            ],
        ];
    }

    public function testProhibitedFreshReturnsBeforeDiscovery(): void
    {
        $app = $this->makeApplication();
        $command = new FreshCommand($migrator = Double::for(Migrator::class)->strict());
        $command->setHypervel($app);
        $migrator->expects('getMigrationConnections')->never();
        FreshCommand::prohibit();

        $this->assertSame(1, $this->runCommand($command, ['--database' => 'sqlite']));
    }

    #[TestWith([['--path' => ['']]])]
    #[TestWith([['--path' => null]])]
    #[TestWith([['--schema-path' => '']])]
    #[TestWith([['--schema-path' => null]])]
    #[TestWith([['--seeder' => '']])]
    public function testABlankPathOrSeederIsRejectedBeforeDiscovery(array $input): void
    {
        $command = new FreshCommand($migrator = Double::for(Migrator::class)->strict());
        $command->setHypervel($this->makeApplication());
        $migrator->expects('getMigrationConnections')->never();
        $output = new BufferedOutput;

        $this->assertSame(1, $this->runCommand($command, $input + ['--database' => 'sqlite'], $output));
        $this->assertStringContainsString('option requires a value.', $output->fetch());
    }

    private function expectPreExistingMigrationTargets(
        Migrator $migrator,
        array $connections,
        ?string $database = 'sqlite',
        bool $repositoryExists = true,
        array $registeredPaths = [],
        ?array $discoveredPaths = null,
    ): void {
        $paths = $discoveredPaths ?? [...$registeredPaths, __DIR__ . DIRECTORY_SEPARATOR . 'migrations'];

        $migrator->expects('paths')->returns($registeredPaths);
        $migrator->expects('getMigrationConnections')->with($paths, $database)->returns($connections);
        $migrator->expects('usingConnection')->times(count($connections))->resolves(function ($name, $callback) {
            return $callback();
        });
        $migrator->expects('repositoryExists')->times(count($connections))->returns($repositoryExists);
    }

    private function makeApplication(string $environment = 'development'): ApplicationDatabaseFreshStub
    {
        $app = new ApplicationDatabaseFreshStub(['env' => $environment, 'config' => new Repository]);
        $app->setBasePath(__DIR__);
        $app->useDatabasePath(__DIR__);

        return $app;
    }

    protected function runCommand(
        FreshCommand $command,
        array $input = [],
        ?OutputInterface $output = null,
    ): int {
        return $command->run(new ArrayInput($input), $output ?? new NullOutput);
    }
}

class ApplicationDatabaseFreshStub extends Application
{
    public function __construct(array $data = [])
    {
        $this->instance('env', 'development');

        foreach ($data as $abstract => $instance) {
            $this->instance($abstract, $instance);
        }

        static::setInstance($this);
    }
}

class TestableFreshCommand extends FreshCommand
{
    public ?RuntimeException $creationFailure = null;

    protected function createMissingDatabase(string $connectionName, Throwable $cause): void
    {
        if ($this->creationFailure !== null) {
            throw $this->creationFailure;
        }

        parent::createMissingDatabase($connectionName, $cause);
    }
}
