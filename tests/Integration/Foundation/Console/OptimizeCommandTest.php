<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console\OptimizeCommandTest;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Console\ClosureCommand;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Concerns\InteractsWithPublishedFiles;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class OptimizeCommandTest extends TestCase
{
    use InteractsWithPublishedFiles;

    protected array $files = [
        'bootstrap/cache/config.php',
        'bootstrap/cache/events.php',
        'bootstrap/cache/routes-v7.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Testbench gives each ParaTest worker its own route cache path outside bootstrap/cache.
        $this->beforeApplicationDestroyed(function () {
            $this->app->make('files')->delete($this->app->getCachedRoutesPath());
        });
    }

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [ServiceProviderWithOptimize::class];
    }

    #[TestWith(['config:cache'])]
    #[TestWith(['route:cache'])]
    #[TestWith(['optimize'])]
    public function testCannotBuildForAnotherEnvironmentInTheCurrentProcess(string $command): void
    {
        $this->artisan($command, ['--env' => 'other-environment'])
            ->expectsOutputToContain('separate process')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->app->getCachedConfigPath());
        $this->assertFileDoesNotExist($this->app->getCachedRoutesPath());
    }

    public function testCanRunOptimizeWithPackageRegisteredCommand(): void
    {
        $this->artisan('optimize')
            ->assertSuccessful()
            ->expectsOutputToContain('my package');
    }

    public function testCanExcludeCommandsByKey(): void
    {
        $this->artisan('optimize', ['--except' => 'my package'])
            ->assertSuccessful()
            ->doesntExpectOutputToContain('my package');
    }

    public function testCanExcludeCommandsByCommand(): void
    {
        $this->artisan('optimize', ['--except' => 'my_package:cache'])
            ->assertSuccessful()
            ->doesntExpectOutputToContain('my_package:cache');
    }
}

class ServiceProviderWithOptimize extends ServiceProvider
{
    public function boot(): void
    {
        $this->commands([
            new ClosureCommand('my_package:cache', fn () => 0),
        ]);

        $this->optimizes(
            optimize: 'my_package:cache',
            key: 'my package',
        );
    }
}
