<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Closure;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\CacheServiceProvider;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\Core\Events\BeforeServerStart;
use Hypervel\Support\Facades\Cache;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;

use function array_key_last;

class CacheServiceProviderTest extends TestCase
{
    use VerifiesDoubles;

    public function testFinalizationRunsAfterEveryProviderCanContribute(): void
    {
        $manager = $this->manager();
        $manager->allowSerializableClassesUsing(
            static fn (): array => [CachePolicyEarlyContribution::class],
        );
        $events = Double::for(Dispatcher::class)->strict();
        $listeners = [];
        $events->expects('listen')
            ->times(2)
            ->resolves(function (mixed $event, mixed $listener) use (&$listeners): void {
                $listeners[$event][] = $listener;
            });
        $bootedCallback = null;
        $application = Double::for(Application::class, override: true)->strict();
        $application->allows('make')->with('config')->returns(new ConfigRepository);
        $application->allows('afterResolving')->with(Schedule::class, Argument::type(Closure::class));
        $application->allows('resolved')->with(Schedule::class)->returns(false);
        $application->expects('make')
            ->with(CacheManager::class)
            ->returns($manager);
        $application->expects('make')
            ->with('events')
            ->returns($events);
        $application->expects('booted')
            ->with(Argument::capture($bootedCallback));

        (new CacheServiceProvider($application->instance()))->boot();

        $manager->allowSerializableClassesUsing(
            static fn (): array => [CachePolicyLateContribution::class],
        );

        $this->assertCount(1, $listeners[BeforeServerStart::class]);
        $this->assertCount(1, $listeners[AfterWorkerStart::class]);
        $this->assertInstanceOf(Closure::class, $bootedCallback);

        $bootedCallback();

        $store = $manager->build(['driver' => 'array', 'serialize' => true]);
        $store->put('objects', [
            new CachePolicyEarlyContribution,
            new CachePolicyLateContribution,
        ], 60);
        $objects = $store->get('objects');

        $this->assertInstanceOf(CachePolicyEarlyContribution::class, $objects[0]);
        $this->assertInstanceOf(CachePolicyLateContribution::class, $objects[1]);

        $this->expectException(LogicException::class);
        $manager->allowSerializableClassesUsing(static fn (): array => []);
    }

    public function testFacadeCallsTheManagerExtensionWithoutResolvingAStore(): void
    {
        $resolver = static fn (): array => [CachePolicyEarlyContribution::class];
        $manager = Double::for(CacheManager::class)->strict();
        $manager->expects('allowSerializableClassesUsing')
            ->with(Argument::same($resolver));
        $manager->expects('store')->never();
        Cache::setFacadeApplication(null);
        Cache::swap($manager);

        try {
            $this->assertSame($manager, Cache::allowSerializableClassesUsing($resolver));
        } finally {
            Cache::clearResolvedInstance();
        }
    }

    /**
     * Create a cache manager with a restricted serializable-class policy.
     */
    private function manager(): CacheManager
    {
        $container = new Container;
        $container->instance('config', new ConfigRepository([
            'cache' => [
                'serializable_classes' => false,
            ],
        ]));

        return new CacheManager($container);
    }
}

class CachePolicyEarlyContribution
{
}

class CachePolicyLateContribution
{
}
