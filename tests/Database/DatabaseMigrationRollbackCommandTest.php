<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\Console\Migrations\RollbackCommand;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Foundation\Application;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class DatabaseMigrationRollbackCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testRollbackCommandCallsMigratorWithProperArguments(): void
    {
        $migrator = Double::for(Migrator::class)->strict();
        $command = new RollbackCommand($migrator);
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->useDatabasePath(__DIR__);
        $command->setHypervel($app);
        $migrator->expects('paths')->returns([]);
        $migrator->expects('usingConnection')->resolves(function (?string $name, callable $callback): mixed {
            return $callback();
        });
        $migrator->expects('setOutput')->returns($migrator);
        $migrator->expects('rollback')->with([__DIR__ . DIRECTORY_SEPARATOR . 'migrations'], ['pretend' => false]);

        $this->runCommand($command);
    }

    public function testRollbackCommandCallsMigratorWithStepOption(): void
    {
        $migrator = Double::for(Migrator::class)->strict();
        $command = new RollbackCommand($migrator);
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->useDatabasePath(__DIR__);
        $command->setHypervel($app);
        $migrator->expects('paths')->returns([]);
        $migrator->expects('usingConnection')->resolves(function (?string $name, callable $callback): mixed {
            return $callback();
        });
        $migrator->expects('setOutput')->returns($migrator);
        $migrator->expects('rollback')->with([__DIR__ . DIRECTORY_SEPARATOR . 'migrations'], ['pretend' => false, 'step' => 2]);

        $this->runCommand($command, ['--step' => 2]);
    }

    public function testRollbackCommandCanBePretended(): void
    {
        $migrator = Double::for(Migrator::class)->strict();
        $command = new RollbackCommand($migrator);
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->useDatabasePath(__DIR__);
        $command->setHypervel($app);
        $migrator->expects('paths')->returns([]);
        $migrator->expects('usingConnection')->resolves(function (?string $name, callable $callback): mixed {
            return $callback();
        });
        $migrator->expects('setOutput')->returns($migrator);
        $migrator->expects('rollback')->with([__DIR__ . DIRECTORY_SEPARATOR . 'migrations'], ['pretend' => true]);

        $this->runCommand($command, ['--pretend' => true, '--database' => 'foo']);
    }

    public function testRollbackCommandCanBePretendedWithStepOption(): void
    {
        $migrator = Double::for(Migrator::class)->strict();
        $command = new RollbackCommand($migrator);
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->useDatabasePath(__DIR__);
        $command->setHypervel($app);
        $migrator->expects('paths')->returns([]);
        $migrator->expects('usingConnection')->resolves(function (?string $name, callable $callback): mixed {
            return $callback();
        });
        $migrator->expects('setOutput')->returns($migrator);
        $migrator->expects('rollback')->with([__DIR__ . DIRECTORY_SEPARATOR . 'migrations'], ['pretend' => true, 'step' => 2]);

        $this->runCommand($command, ['--pretend' => true, '--database' => 'foo', '--step' => 2]);
    }

    public function testRollbackCommandCallsMigratorWithBatchOption(): void
    {
        $migrator = Double::for(Migrator::class)->strict();
        $command = new RollbackCommand($migrator);
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->useDatabasePath(__DIR__);
        $command->setHypervel($app);
        $migrator->expects('paths')->returns([]);
        $migrator->expects('usingConnection')->resolves(function (?string $name, callable $callback): mixed {
            return $callback();
        });
        $migrator->expects('setOutput')->returns($migrator);
        $migrator->expects('rollback')->with([__DIR__ . DIRECTORY_SEPARATOR . 'migrations'], ['pretend' => false, 'batch' => 3]);

        $this->runCommand($command, ['--batch' => 3]);
    }

    #[TestWith([['--step' => 'abc']])]
    #[TestWith([['--step' => 0]])]
    #[TestWith([['--step' => '']])]
    #[TestWith([['--batch' => '-1']])]
    #[TestWith([['--step' => 1, '--batch' => 1]])]
    public function testAnInvalidLimitIsRejectedBeforeAnythingIsRolledBack(array $input): void
    {
        $migrator = Double::for(Migrator::class)->strict();
        $command = new RollbackCommand($migrator);
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->useDatabasePath(__DIR__);
        $command->setHypervel($app);
        $migrator->expects('paths')->returns([]);

        $this->assertSame(1, $this->runCommand($command, $input));
    }

    public function testABlankPathIsRejectedBeforeTheDatabaseIsOpened(): void
    {
        $migrator = Double::for(Migrator::class)->strict();
        $command = new RollbackCommand($migrator);
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->useDatabasePath(__DIR__);
        $command->setHypervel($app);

        $this->assertSame(1, $this->runCommand($command, ['--path' => ['']]));

        $migrator->unused();
    }

    /**
     * Run the rollback command.
     */
    protected function runCommand(RollbackCommand $command, array $input = []): int
    {
        return $command->run(new ArrayInput($input), new NullOutput);
    }
}
