<?php

declare(strict_types=1);

namespace Hypervel\Tests\Container\SharedInstanceLookupTest;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

class SharedInstanceLookupTest extends TestCase
{
    public function testEveryNameOfAServiceReturnsItsSharedInstance(): void
    {
        $container = $this->container();
        $service = $container->make('service');

        $this->assertInstanceOf(Service::class, $service);
        $this->assertSame($service, $container->make(ServiceContract::class));
        $this->assertSame($service, $container->get('service'));
        $this->assertSame($container->make(Plain::class), $container->get(Plain::class));
    }

    public function testAnInstanceSetLaterReplacesTheServiceUnderEveryName(): void
    {
        $container = $this->container();

        $container->instance('service', $replacement = new Service);

        $this->assertSame($replacement, $container->make('service'));
        $this->assertSame($replacement, $container->make(ServiceContract::class));
        $this->assertSame($replacement, $container->get('service'));
    }

    /**
     * @param Closure(Container): void $change
     */
    #[DataProvider('changeProvider')]
    public function testAChangedServiceIsBuiltAgain(Closure $change): void
    {
        $container = $this->container();
        $before = $container->make(Plain::class);

        $change($container);

        $this->assertNotSame($before, $container->make(Plain::class));
        $this->assertNotSame($before, $container->get(Plain::class));
    }

    /**
     * @return iterable<string, array{Closure(Container): void}>
     */
    public static function changeProvider(): iterable
    {
        yield 'instance()' => [fn (Container $container) => $container->instance(Plain::class, new Plain)];
        yield 'singleton()' => [fn (Container $container) => $container->singleton(Plain::class)];
        yield 'bind()' => [fn (Container $container) => $container->bind(Plain::class)];
        yield 'scoped()' => [fn (Container $container) => $container->scoped(Plain::class)];
        yield 'extend()' => [fn (Container $container) => $container->extend(Plain::class, function (Plain $plain, Container $container) {
            $container->make(Plain::class);

            return new Plain;
        })];
        yield 'forgetInstance()' => [fn (Container $container) => $container->forgetInstance(Plain::class)];
        yield 'forgetInstances()' => [fn (Container $container) => $container->forgetInstances()];
        yield 'flush()' => [fn (Container $container) => $container->flush()];
    }

    public function testAnExtendedSingletonIsReturnedUnderEveryName(): void
    {
        $container = $this->container();

        $container->extend('service', function (Service $service, Container $container) {
            $container->make(ServiceContract::class);

            return new Other;
        });

        $this->assertInstanceOf(Other::class, $container->make('service'));
        $this->assertInstanceOf(Other::class, $container->make(ServiceContract::class));
    }

    public function testAnAliasPointedAtAnotherServiceIsFollowed(): void
    {
        $container = new Container;
        $container->singleton('service', fn () => new Service);
        $container->singleton('other', fn () => new Other);
        $container->alias('service', ServiceContract::class);
        $container->make(ServiceContract::class);
        $container->make(ServiceContract::class);

        $container->alias('other', ServiceContract::class);

        $this->assertInstanceOf(Other::class, $container->make(ServiceContract::class));
    }

    public function testAContextualBindingAddedLaterIsUsed(): void
    {
        $container = $this->container();

        $container->when(Consumer::class)->needs(ServiceContract::class)->give(Other::class);

        $this->assertInstanceOf(Other::class, $container->make(Consumer::class)->service);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAServiceWithAContextualBindingIsResolvedPerConsumer(bool $aliasedAfterBinding): void
    {
        $container = new Container;
        $container->singleton('service', fn () => new Service);

        if ($aliasedAfterBinding) {
            // The binding is then stored under the contract's own name, and found through the alias.
            $container->when(Consumer::class)->needs(ServiceContract::class)->give(Other::class);
            $container->alias('service', ServiceContract::class);
        } else {
            $container->alias('service', ServiceContract::class);
            $container->when(Consumer::class)->needs(ServiceContract::class)->give(Other::class);
        }

        $container->make(ServiceContract::class);
        $container->make(ServiceContract::class);

        $this->assertInstanceOf(Service::class, $container->make(ServiceContract::class));
        $this->assertInstanceOf(Other::class, $container->make(Consumer::class)->service);
    }

    #[TestWith([null, 'service'])]
    #[TestWith(['service', 'service'])]
    #[TestWith([Plain::class, SpecialPlain::class])]
    public function testBeforeResolvingCallbacksRunOnEveryLookup(?string $type, string $name): void
    {
        $container = $this->container();
        $container->make($name);
        $container->make($name);
        $calls = 0;
        $callback = function () use (&$calls): void {
            ++$calls;
        };

        $type === null ? $container->beforeResolving($callback) : $container->beforeResolving($type, $callback);

        $container->make($name);
        $container->make($name);
        $container->get($name);

        $this->assertSame(3, $calls);
    }

    /**
     * @param class-string<CountingContainer> $containerClass
     */
    #[TestWith([ResolveCountingContainer::class])]
    #[TestWith([AliasCountingContainer::class])]
    #[TestWith([BeforeResolvingCountingContainer::class])]
    public function testAContainerClassThatCustomizesResolutionHasItsMethodCalledOnEveryLookup(string $containerClass): void
    {
        $container = new $containerClass;
        $container->make(Plain::class);
        $container->make(Plain::class);
        $calls = $container->calls;

        $container->make(Plain::class);

        $this->assertGreaterThan($calls, $container->calls);
    }

    private function container(): Container
    {
        $container = new Container;
        $container->singleton('service', fn () => new Service);
        $container->alias('service', ServiceContract::class);

        // A second lookup finds the built instance and records it under that name.
        foreach (['service', ServiceContract::class, Plain::class] as $name) {
            $container->make($name);
            $container->make($name);
        }

        return $container;
    }
}

interface ServiceContract
{
}

class Service implements ServiceContract
{
}

class Other implements ServiceContract
{
}

class Plain
{
}

class SpecialPlain extends Plain
{
}

abstract class CountingContainer extends Container
{
    public int $calls = 0;
}

class ResolveCountingContainer extends CountingContainer
{
    protected function resolve(string $abstract, array $parameters = [], bool $raiseEvents = true, bool $transient = false): mixed
    {
        ++$this->calls;

        return parent::resolve($abstract, $parameters, $raiseEvents, $transient);
    }
}

class AliasCountingContainer extends CountingContainer
{
    public function getAlias(string $abstract): string
    {
        ++$this->calls;

        return parent::getAlias($abstract);
    }
}

class BeforeResolvingCountingContainer extends CountingContainer
{
    protected function fireBeforeResolvingCallbacks(string $abstract, array $parameters = []): void
    {
        ++$this->calls;

        parent::fireBeforeResolvingCallbacks($abstract, $parameters);
    }
}

class Consumer
{
    public function __construct(public ServiceContract $service)
    {
    }
}
