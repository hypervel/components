<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Support\Providers;

use Hypervel\Auth\Events\Registered;
use Hypervel\Auth\Listeners\SendEmailVerificationNotification;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Events\DiscoverEvents;
use Hypervel\Foundation\Support\Providers\EventServiceProvider;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Events\PostPublished;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Listeners\SendPostPublishedNotification;
use Hypervel\Tests\Integration\Foundation\Fixtures\EventDiscovery\Events\EventOne;
use Hypervel\Tests\Integration\Foundation\Fixtures\EventDiscovery\Listeners\Listener;
use ReflectionMethod;

use function dirname;
use function file_put_contents;
use function is_dir;
use function symlink;
use function var_export;

class EventServiceProviderTest extends TestCase
{
    public function testGetEventsMergesDiscoveredEventsWithListens(): void
    {
        $provider = new EventServiceProviderWithDiscovery($this->app);

        $this->app->make(DiscoverEvents::class)->configure([
            __DIR__ . '/../../../Integration/Foundation/Fixtures/EventDiscovery/Listeners',
        ]);

        $events = $provider->getEvents();

        // Should have events from both discovery and $listen
        $this->assertArrayHasKey(EventOne::class, $events);
        $this->assertArrayHasKey('App\Events\CustomEvent', $events);
        $this->assertContains('App\Listeners\CustomListener', $events['App\Events\CustomEvent']);
    }

    public function testGetEventsReadsFromCacheWhenCached(): void
    {
        $cachePath = $this->app->getCachedEventsPath();
        $cacheDir = dirname($cachePath);

        if (! is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        $cachedData = [
            EventServiceProvider::class => [
                'App\Events\CachedEvent' => ['App\Listeners\CachedListener'],
            ],
        ];

        file_put_contents($cachePath, '<?php return ' . var_export($cachedData, true) . ';');

        try {
            $this->app->instance('events.cached', true);

            $provider = new EventServiceProvider($this->app);
            $events = $provider->getEvents();

            $this->assertSame(
                ['App\Events\CachedEvent' => ['App\Listeners\CachedListener']],
                $events
            );
        } finally {
            @unlink($cachePath);
        }
    }

    public function testGetEventsReturnsEmptyWhenCachedButProviderNotInCache(): void
    {
        $cachePath = $this->app->getCachedEventsPath();
        $cacheDir = dirname($cachePath);

        if (! is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        file_put_contents($cachePath, '<?php return [];');

        try {
            $this->app->instance('events.cached', true);

            $provider = new EventServiceProvider($this->app);
            $events = $provider->getEvents();

            $this->assertSame([], $events);
        } finally {
            @unlink($cachePath);
        }
    }

    public function testShouldDiscoverEventsReturnsTrueForBaseClass(): void
    {
        $provider = new EventServiceProvider($this->app);

        $this->assertTrue($provider->shouldDiscoverEvents());
    }

    public function testShouldDiscoverEventsReturnsFalseForSubclass(): void
    {
        $provider = new EventServiceProviderWithListens($this->app);

        $this->assertFalse($provider->shouldDiscoverEvents());
    }

    public function testDisableEventDiscovery(): void
    {
        $this->app->make(DiscoverEvents::class)->configure(false);

        $provider = new EventServiceProvider($this->app);

        $this->assertFalse($provider->shouldDiscoverEvents());
    }

    public function testSetEventDiscoveryPaths(): void
    {
        $this->app->make(DiscoverEvents::class)->configure(['/custom/path']);

        $discovery = $this->app->make(DiscoverEvents::class);
        $paths = $discovery->paths();

        $this->assertSame(['/custom/path'], $paths);
    }

    public function testDiscoversListenersFromAWildcardUnderALiteralBasePath(): void
    {
        $base = $this->app->basePath();
        $project = ParallelTesting::tempDir('EventDiscovery [a]');
        $files = new Filesystem;
        $files->deleteDirectory($project);

        try {
            mkdir($project . '/bootstrap', recursive: true);
            mkdir($project . '/app/Domain', recursive: true);
            symlink(__DIR__ . '/../../../Integration/Foundation/Fixtures/EventDiscovery', $project . '/app/Domain/Billing');

            $this->app->setBasePath($project);
            $this->app->make(DiscoverEvents::class)->configure([$project . '/bootstrap/../app/Domain/*/Listeners']);

            $events = (new EventServiceProvider($this->app))->discoverEvents();

            $this->assertContains(Listener::class . '@handle', $events[EventOne::class] ?? []);
        } finally {
            $this->app->setBasePath($base);
            $files->deleteDirectory($project);
        }
    }

    public function testAddEventDiscoveryPaths(): void
    {
        $this->app->make(DiscoverEvents::class)->configure(['/first/path']);
        $this->app->make(DiscoverEvents::class)->addPaths('/second/path');

        $discovery = $this->app->make(DiscoverEvents::class);
        $paths = $discovery->paths();

        $this->assertContains('/first/path', $paths);
        $this->assertContains('/second/path', $paths);
    }

    public function testAddEventDiscoveryPathsKeepsTheDefaultListenersDirectory(): void
    {
        $this->app->make(DiscoverEvents::class)->addPaths('/second/path');

        $discovery = $this->app->make(DiscoverEvents::class);

        $this->assertSame([$this->app->path('Listeners'), '/second/path'], $discovery->paths());
    }

    public function testSetEventDiscoveryPathsReplacesPreviouslyAddedPaths(): void
    {
        $this->app->make(DiscoverEvents::class)->addPaths('/added/path');
        $this->app->make(DiscoverEvents::class)->configure(['/only/path']);

        $discovery = $this->app->make(DiscoverEvents::class);

        $this->assertSame(['/only/path'], $discovery->paths());
    }

    public function testAddEventDiscoveryPathsDeduplicates(): void
    {
        $this->app->make(DiscoverEvents::class)->configure(['/first/path']);
        $this->app->make(DiscoverEvents::class)->addPaths('/first/path');

        $discovery = $this->app->make(DiscoverEvents::class);
        $paths = $discovery->paths();

        $this->assertCount(1, $paths);
    }

    public function testDiscoverEventsWithinDefaultsToListenersDirectory(): void
    {
        $discovery = $this->app->make(DiscoverEvents::class);
        $paths = $discovery->paths();

        $this->assertSame([$this->app->path('Listeners')], $paths);
    }

    public function testModuleListenersAreDiscovered(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry());

        $events = (new EventServiceProvider($this->app))->discoverEvents();

        $this->assertSame([SendPostPublishedNotification::class . '@handle'], $events[PostPublished::class]);
    }

    public function testModuleListenersAreDiscoveredAlongsideCustomDiscoveryPaths(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry());
        $this->app->make(DiscoverEvents::class)->configure(['/custom/path']);

        $events = (new EventServiceProvider($this->app))->discoverEvents();

        $this->assertArrayHasKey(PostPublished::class, $events);
    }

    public function testListenersOfDisabledModulesAreNotDiscovered(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(disabled: ['blog', 'billing']));

        $events = (new EventServiceProvider($this->app))->discoverEvents();

        $this->assertArrayNotHasKey(PostPublished::class, $events);
    }

    public function testModuleListenersAreNotDiscoveredWhenDiscoveryIsDisabled(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry());
        $this->app->make(DiscoverEvents::class)->configure(false);

        $this->assertSame([], (new EventServiceProvider($this->app))->getEvents());
    }

    public function testDiscoverySettingsBelongToOneApplication(): void
    {
        $first = Application::configure(__DIR__)->withEvents(discover: false)->create();
        $second = Application::configure(__DIR__)->withEvents(discover: false)
            ->withEvents(discover: [__DIR__ . '/../../../Integration/Foundation/Fixtures/EventDiscovery/Listeners'])
            ->create();
        $second->instance(ModuleRegistry::class, new ModuleRegistry([], $second->basePath('vendor')));

        $this->assertArrayHasKey(EventOne::class, (new EventServiceProvider($second))->getEvents());
        $this->assertFalse((new EventServiceProvider($first))->shouldDiscoverEvents());
    }

    public function testRegistersListenersOnTheProvidersApplication(): void
    {
        $app = new Application(__DIR__);
        $app->register(EventServiceProviderWithListens::class);
        $app->boot();

        $this->assertTrue($app->make('events')->hasListeners('App\Events\CustomEvent'));
        $this->assertFalse($this->app->make('events')->hasListeners('App\Events\CustomEvent'));
    }

    public function testConfigureEmailVerificationRegistersListenerWhenNotInListen(): void
    {
        $provider = new EventServiceProvider($this->app);

        $reflection = new ReflectionMethod($provider, 'configureEmailVerification');
        $reflection->invoke($provider);

        $dispatcher = $this->app->make('events');
        $this->assertTrue($dispatcher->hasListeners(Registered::class));
    }

    public function testConfigureEmailVerificationSkipsWhenAlreadyInListen(): void
    {
        $provider = new EventServiceProviderWithEmailVerification($this->app);

        $reflection = new ReflectionMethod($provider, 'configureEmailVerification');
        $reflection->invoke($provider);

        $dispatcher = $this->app->make('events');
        $listeners = $dispatcher->getListeners(Registered::class);

        // configureEmailVerification() should skip because Registered is already
        // in $listen with SendEmailVerificationNotification. No listener registered.
        $this->assertCount(0, $listeners);
    }
}

class EventServiceProviderWithListens extends EventServiceProvider
{
    protected array $listen = [
        'App\Events\CustomEvent' => [
            'App\Listeners\CustomListener',
        ],
    ];
}

class EventServiceProviderWithEmailVerification extends EventServiceProvider
{
    protected array $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
    ];
}

class EventServiceProviderWithDiscovery extends EventServiceProvider
{
    protected array $listen = [
        'App\Events\CustomEvent' => [
            'App\Listeners\CustomListener',
        ],
    ];

    public function shouldDiscoverEvents(): bool
    {
        return true;
    }
}
