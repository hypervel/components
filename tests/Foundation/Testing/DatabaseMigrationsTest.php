<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Testing\Concerns\InteractsWithConsole;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Testing\Fixtures\ConsoleKernelSpy;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class DatabaseMigrationsTest extends TestCase
{
    use DatabaseMigrations;
    use InteractsWithConsole;
    use VerifiesDoubles;

    protected bool $dropViews = false;

    protected bool $dropTypes = false;

    private bool $runSeeder = false;

    private string|false $seederClass = false;

    public function setUp(): void
    {
        parent::setUp();

        $this->withoutMockingConsoleOutput();
    }

    public function tearDown(): void
    {
        $this->dropViews = false;
        $this->dropTypes = false;
        parent::tearDown();
    }

    /**
     * Determine whether to run the default seeder.
     */
    protected function shouldSeed(): bool
    {
        return $this->runSeeder;
    }

    /**
     * Get the seeder selected by the test.
     */
    protected function seeder(): string|false
    {
        return $this->seederClass;
    }

    protected function setUpTraits(): array
    {
        return [];
    }

    public function testRefreshTestDatabaseDefault(): void
    {
        $kernel = new ConsoleKernelSpy;
        $this->app = new Application;
        $this->app->singleton('config', fn () => new Repository(['database' => ['default' => 'default']]));
        $this->app->singleton(KernelContract::class, fn () => $kernel);

        // A kernel spy rebuilds no databases, so teardown must issue no further commands.
        $this->beforeApplicationDestroyed(function () use ($kernel): void {
            $this->assertSame([
                ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seed' => false]],
            ], $kernel->calls);
        });

        $this->runDatabaseMigrations();

        $this->assertSame([
            ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seed' => false]],
        ], $kernel->calls);
        $this->assertSame([null], $kernel->setArtisanCalls);
    }

    public function testRefreshTestDatabaseWithDropViewsOption(): void
    {
        $this->dropViews = true;

        $kernel = new ConsoleKernelSpy;
        $this->app = new Application;
        $this->app->singleton('config', fn () => new Repository(['database' => ['default' => 'default']]));
        $this->app->singleton(KernelContract::class, fn () => $kernel);

        $this->beforeApplicationDestroyed(function () use ($kernel): void {
            $this->assertSame([
                ['migrate:fresh', ['--drop-views' => true, '--drop-types' => false, '--seed' => false]],
            ], $kernel->calls);
        });

        $this->runDatabaseMigrations();

        $this->assertSame([
            ['migrate:fresh', ['--drop-views' => true, '--drop-types' => false, '--seed' => false]],
        ], $kernel->calls);
        $this->assertSame([null], $kernel->setArtisanCalls);
    }

    public function testRefreshTestDatabaseWithDropTypesOption(): void
    {
        $this->dropTypes = true;

        $kernel = new ConsoleKernelSpy;
        $this->app = new Application;
        $this->app->singleton('config', fn () => new Repository(['database' => ['default' => 'default']]));
        $this->app->singleton(KernelContract::class, fn () => $kernel);

        $this->beforeApplicationDestroyed(function () use ($kernel): void {
            $this->assertSame([
                ['migrate:fresh', ['--drop-views' => false, '--drop-types' => true, '--seed' => false]],
            ], $kernel->calls);
        });

        $this->runDatabaseMigrations();

        $this->assertSame([
            ['migrate:fresh', ['--drop-views' => false, '--drop-types' => true, '--seed' => false]],
        ], $kernel->calls);
        $this->assertSame([null], $kernel->setArtisanCalls);
    }

    public function testRefreshTestDatabaseWithSeedOption(): void
    {
        $this->runSeeder = true;

        $kernel = new ConsoleKernelSpy;
        $this->app = new Application;
        $this->app->singleton('config', fn () => new Repository(['database' => ['default' => 'default']]));
        $this->app->singleton(KernelContract::class, fn () => $kernel);

        $this->beforeApplicationDestroyed(function () use ($kernel): void {
            $this->assertSame([
                ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seed' => true]],
            ], $kernel->calls);
        });

        $this->runDatabaseMigrations();

        $this->assertSame([
            ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seed' => true]],
        ], $kernel->calls);
        $this->assertSame([null], $kernel->setArtisanCalls);
    }

    public function testRefreshTestDatabaseWithSeederOption(): void
    {
        $this->seederClass = 'seeder';

        $kernel = new ConsoleKernelSpy;
        $this->app = new Application;
        $this->app->singleton('config', fn () => new Repository(['database' => ['default' => 'default']]));
        $this->app->singleton(KernelContract::class, fn () => $kernel);

        $this->beforeApplicationDestroyed(function () use ($kernel): void {
            $this->assertSame([
                ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seeder' => 'seeder']],
            ], $kernel->calls);
        });

        $this->runDatabaseMigrations();

        $this->assertSame([
            ['migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seeder' => 'seeder']],
        ], $kernel->calls);
        $this->assertSame([null], $kernel->setArtisanCalls);
    }

    public function testRunDatabaseMigrationsRunsUnmockedWhenMockConsoleOutputIsEnabled(): void
    {
        $this->mockConsoleOutput = true;

        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('call')
            ->with('migrate:fresh', ['--drop-views' => false, '--drop-types' => false, '--seed' => false])
            ->returns(0);
        $kernel->expects('setArtisan')->with(null);

        $this->app = new Application;
        $this->app->singleton('config', fn () => new Repository(['database' => ['default' => 'default']]));
        $this->app->singleton(KernelContract::class, fn () => $kernel);

        $this->runDatabaseMigrations();
    }
}
