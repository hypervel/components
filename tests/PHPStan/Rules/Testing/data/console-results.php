<?php

declare(strict_types=1);

namespace Hypervel\Testbench;

use Hypervel\Foundation\Configuration\Routing;
use Hypervel\Console\Application;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Foundation\Support\Providers\RouteServiceProvider;
use Hypervel\Foundation\Events\DiscoverEvents;
use Hypervel\Support\Facades\URL;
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

    public function bootstrap(Routing $routing): void
    {
        Application::starting(static function (): void {});
        Artisan::discoveredCommands();
        RouteServiceProvider::beforeLoadingRoutes(static function (): void {});
        $routing->beforeLoadingRoutes(static function (): void {});
        DiscoverEvents::flushState();
        URL::setRootControllerNamespace('App');
        \Hypervel\Testbench\Bootstrapper::explicitApplicationBasePath();
    }

    public function generators(\Hypervel\Console\GeneratorCommand $command): void
    {
        $command->alreadyExists('Example');
        $command->resolveStubPath('example.stub');
    }

    public function publishing(\Hypervel\Support\ProviderRegistrations $registrations): void
    {
        \Hypervel\Support\ServiceProvider::pathsToPublish();
        $registrations->pathsToPublish();
        \Hypervel\Foundation\Console\VendorPublishCommand::dontUpdateMigrationDates();
        \Hypervel\Foundation\Console\EventListCommand::resolveEventsUsing(null);
        $registrations->publishableMigrationPaths();
    }
}
