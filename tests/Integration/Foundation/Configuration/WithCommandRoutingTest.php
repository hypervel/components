<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Configuration;

use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Foundation\Application;
use Hypervel\Support\Facades\Facade;
use Hypervel\Testbench\TestCase;
use ReflectionProperty;

use function count;
use function range;

class WithCommandRoutingTest extends TestCase
{
    /**
     * Create the application with command route discovery.
     */
    protected function resolveApplication(): Application
    {
        return Application::configure(static::applicationBasePath())
            ->withRouting(commands: __DIR__ . '/Fixtures/console.php')
            ->create();
    }

    public function testCommandRoutesAreLoaded(): void
    {
        $this->assertArrayHasKey('test:inspire', $this->app->make(ConsoleKernel::class)->all());
    }

    public function testResolvingTheConsoleKernelInAClonedApplicationDoesNotRetainItOnTheBaseApplication(): void
    {
        $this->app->forgetInstance(ConsoleKernel::class);

        $bootedCallbacks = new ReflectionProperty(Application::class, 'bootedCallbacks');
        $before = count($bootedCallbacks->getValue($this->app));

        foreach (range(1, 3) as $request) {
            $sandbox = clone $this->app;
            $this->setCurrentApplication($sandbox);

            try {
                $this->assertArrayHasKey('test:inspire', $sandbox->make(ConsoleKernel::class)->all());
            } finally {
                $this->setCurrentApplication($this->app);
            }
        }

        $this->assertCount($before, $bootedCallbacks->getValue($this->app));
    }

    /**
     * Make the application current for container and facade lookups.
     */
    protected function setCurrentApplication(Application $app): void
    {
        $app->instance('app', $app);
        $app->instance(Container::class, $app);

        Container::setInstance($app);

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }
}
