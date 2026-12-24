<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Events\Dispatcher;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Console\Kernel;
use Hypervel\Foundation\Testing\CachedState;
use Hypervel\Foundation\Testing\WithCachedCommands;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Tests\Foundation\Console\Fixtures\CachedCommands\App\Console\Commands\DiscoveredCommand;
use Hypervel\Tests\TestCase;

use function realpath;

class WithCachedCommandsTest extends TestCase
{
    protected function tearDown(): void
    {
        CachedState::$cachedCommands = null;

        parent::tearDown();
    }

    public function testCommandsAreDiscoveredOnceAndStillRegisteredOnLaterApplications(): void
    {
        $first = $this->makeKernel();
        $first->bootstrap();

        $testCase = $this->makeTestCase(Container::getInstance());
        $testCase->setUpWithCachedCommands();

        $this->assertSame([DiscoveredCommand::class], CachedState::$cachedCommands);

        $second = $this->makeKernel();
        $second->bootstrap();

        $this->assertSame(1, $first->loads);
        $this->assertSame(0, $second->loads);
        $this->assertSame([DiscoveredCommand::class], $second->discoveredCommands());
        $this->assertTrue($second->getArtisan()->has('discovered-command'));
        $this->assertTrue($second->getArtisan()->has('route-closure-command'));
        $this->assertNotSame(
            $first->getArtisan()->get('route-closure-command'),
            $second->getArtisan()->get('route-closure-command'),
        );

        $testCase->tearDownWithCachedCommands();

        $third = $this->makeKernel();
        $third->bootstrap();

        $this->assertSame(1, $third->loads);
        $this->assertTrue($third->getArtisan()->has('discovered-command'));
    }

    public function testCommandsAreNotCachedBeforeTheKernelHasDiscoveredThem(): void
    {
        $this->makeKernel();

        $testCase = $this->makeTestCase(Container::getInstance());
        $testCase->setUpWithCachedCommands();

        $this->assertNull(CachedState::$cachedCommands);

        $kernel = $this->makeKernel();
        $kernel->bootstrap();

        $this->assertSame(1, $kernel->loads);
        $this->assertTrue($kernel->getArtisan()->has('discovered-command'));
    }

    protected function makeKernel(): WithCachedCommandsTestKernel
    {
        $basePath = realpath(__DIR__ . '/../Console/Fixtures/CachedCommands');

        $app = new Application($basePath);
        $app->useAppPath($basePath . '/App');
        $app->instance(ModuleRegistry::class, new ModuleRegistry([], $app->basePath('vendor')));
        $app->bootstrapWith([]);
        $events = new Dispatcher($app);
        $app->instance('events', $events);

        Container::setInstance($app);

        $kernel = (new WithCachedCommandsTestKernel($app, $events))
            ->addCommandPaths([$basePath . '/App/Console/Commands'])
            ->addCommandRoutePaths([$basePath . '/routes/console.php']);

        $app->instance(KernelContract::class, $kernel);

        return $kernel;
    }

    protected function makeTestCase(Application $app): object
    {
        return new class($app) {
            use WithCachedCommands {
                setUpWithCachedCommands as public;
                tearDownWithCachedCommands as public;
            }

            public function __construct(public Application $app)
            {
            }
        };
    }
}

class WithCachedCommandsTestKernel extends Kernel
{
    public int $loads = 0;

    protected function load(array|string $paths): void
    {
        ++$this->loads;

        parent::load($paths);
    }

    protected function shouldDiscoverCommands(): bool
    {
        return true;
    }
}
