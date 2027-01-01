<?php

declare(strict_types=1);

namespace Hypervel\Testbench;

use Hypervel\Database\Console\DbCommand;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Testbench\Contracts\TestCase as TestContract;
use Hypervel\Testing\TestResponse;

class ConsoleCalls extends TestCase
{
    public function inspect(TestContract $test, TestResponse $response): void
    {
        artisan($this, 'env');
        $this->withoutMockingConsoleOutput();
        $test->mockArtisan('env');
        $this->artisan('env')->expectsOutput('production');
        $test->artisan('env')->assertOk();
        $response->assertOk();
        $this->artisan('env')->assertSuccessful();
        $this->realArtisan('env');
        $this->artisan('env')->expectspromptsinfo('production');
    }

    public function realArtisan(string $name): int
    {
        return 0;
    }

    public function databaseClient(DbCommand $command): void
    {
        $command->getCommand([]);
        $command->commandArguments([]);
        $command->commandEnvironment([]);
        Migrator::resolveMigrationConnectionName('primary');
    }
}
