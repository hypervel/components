<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Database\ConnectionScope;
use Hypervel\Database\Console\Migrations\InstallCommand;
use Hypervel\Database\Migrations\MigrationRepositoryInterface;
use Hypervel\Foundation\Application;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class DatabaseMigrationInstallCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testFireCallsRepositoryToInstall(): void
    {
        $app = new ApplicationDatabaseInstallStub;
        $app->instance('config', new Repository);
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $command = new InstallCommand($repository);
        $command->setHypervel($app);
        $repository->expects('setSource')->with('foo');
        $repository->expects('createRepository');
        $repository->expects('repositoryExists')->returns(false);

        $this->runCommand($command, ['--database' => 'foo']);
    }

    public function testFireCallsRepositoryToInstallExists(): void
    {
        $app = new ApplicationDatabaseInstallStub;
        $app->instance('config', new Repository);
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $command = new InstallCommand($repository);
        $command->setHypervel($app);
        $repository->expects('setSource')->with('foo');
        $repository->expects('repositoryExists')->returns(true);
        $repository->expects('createRepository')->never();

        $this->runCommand($command, ['--database' => 'foo']);
    }

    public function testSetSourceReceivesSwappedNameWhenMigrationsConnectionConfigured(): void
    {
        $app = new ApplicationDatabaseInstallStub;
        $app->instance('config', new Repository([
            'database' => [
                'connections' => [
                    'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
                    'pgsql' => ['driver' => 'pgsql'],
                ],
            ],
        ]));

        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $command = new InstallCommand($repository);
        $command->setHypervel($app);
        $repository->expects('setSource')->with('pgsql');
        $repository->expects('repositoryExists')->returns(false);
        $repository->expects('createRepository');

        $this->runCommand($command, ['--database' => 'pgsql-pooled']);
    }

    public function testSetSourceRoutesThroughDefaultWhenNoDatabaseOptionGiven(): void
    {
        // Regression for the null-handling fix: when no --database is passed
        // and the configured default is a pooled connection with a
        // migrations_connection sibling, install must still route to the
        // direct connection rather than landing on the pooled one.
        $app = new ApplicationDatabaseInstallStub;
        $app->instance('config', new Repository([
            'database' => [
                'default' => 'pgsql-pooled',
                'connections' => [
                    'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
                    'pgsql' => ['driver' => 'pgsql'],
                ],
            ],
        ]));

        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $command = new InstallCommand($repository);
        $command->setHypervel($app);
        $repository->expects('setSource')->with('pgsql');
        $repository->expects('repositoryExists')->returns(true);
        $repository->expects('createRepository')->never();

        $this->runCommand($command);
    }

    public function testSetSourceHonorsContextOverrideWhenNoDatabaseOptionGiven(): void
    {
        // End-to-end regression for the "effective default" fix at the
        // command level. Scenario: a caller wraps the command in
        // DB::usingConnection('tenant-pooled', ...) so Context holds the
        // scoped default. config.default is unrelated. migrate:install must
        // route to the Context target's migrations_connection, not to the
        // configured default's sibling.
        $app = new ApplicationDatabaseInstallStub;
        $app->instance('config', new Repository([
            'database' => [
                'default' => 'pgsql',
                'connections' => [
                    'pgsql' => ['driver' => 'pgsql'],
                    'tenant-pooled' => [
                        'driver' => 'pgsql',
                        'migrations_connection' => 'tenant-direct',
                    ],
                    'tenant-direct' => ['driver' => 'pgsql'],
                ],
            ],
        ]));

        $app->make(ConnectionScope::class)->setOverride('tenant-pooled');

        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $command = new InstallCommand($repository);
        $command->setHypervel($app);
        $repository->expects('setSource')->with('tenant-direct');
        $repository->expects('repositoryExists')->returns(true);
        $repository->expects('createRepository')->never();

        $this->runCommand($command);
    }

    /**
     * Run the command with the given options.
     */
    protected function runCommand(InstallCommand $command, array $options = []): int
    {
        return $command->run(new ArrayInput($options), new NullOutput);
    }
}

class ApplicationDatabaseInstallStub extends Application
{
    public function __construct()
    {
        $this->instance('env', 'development');
        $this->instance('config', new Repository);
        $this->alias('config', ConfigRepository::class);

        static::setInstance($this);
    }

    public function environment(...$environments): bool|string
    {
        return 'development';
    }
}
