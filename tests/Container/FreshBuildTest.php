<?php

declare(strict_types=1);

namespace Hypervel\Tests\Container\FreshBuildTest;

use ArrayObject;
use Closure;
use Hypervel\Container\Attributes\Bind;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Container\CircularDependencyException;
use Hypervel\Contracts\Container\SelfBuilding;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;

use function get_object_vars;

class FreshBuildTest extends TestCase
{
    /**
     * @param Closure(Container, ArrayObject<int, string>): void $prepare
     * @param array<string, mixed> $parameters
     * @param list<string> $steps
     */
    #[DataProvider('resolutionProvider')]
    public function testEveryResolutionBuildsAnewAndRunsTheSameSteps(Closure $prepare, string $name, array $parameters, array $steps): void
    {
        $container = new Container;
        $log = new ArrayObject;
        // A booted application holds typed callbacks for classes other than the one resolved.
        $container->afterResolving(Unrelated::class, fn () => $log->append('unrelated'));
        $prepare($container, $log);

        $first = $container->make($name, $parameters);

        $this->assertSame($steps, $log->exchangeArray([]));
        $resolved = $container->resolved($name);

        $later = $container->make($name, $parameters);

        $this->assertSame($steps, $log->getArrayCopy());
        $this->assertSame($resolved, $container->resolved($name));
        $this->assertNotSame($first, $later);
        $this->assertSame([$first::class, get_object_vars($first)], [$later::class, get_object_vars($later)]);
    }

    /**
     * @return iterable<string, array{Closure(Container, ArrayObject<int, string>): void, string, array<string, mixed>, list<string>}>
     */
    public static function resolutionProvider(): iterable
    {
        yield 'a closure binding' => [
            function (Container $container, ArrayObject $log): void {
                $container->bind('service', fn () => new Service);
                $container->resolving('service', fn () => $log->append('resolving'));
                $container->afterResolving(Service::class, fn () => $log->append('after resolving'));
            },
            'service',
            [],
            ['resolving', 'after resolving'],
        ];

        yield 'an alias of a closure binding' => [
            function (Container $container, ArrayObject $log): void {
                $container->bind('service', fn () => new Service);
                $container->alias('service', ServiceContract::class);
                $container->resolving('service', fn () => $log->append('resolving'));
            },
            ServiceContract::class,
            [],
            ['resolving'],
        ];

        yield 'a class bound to its contract' => [
            function (Container $container, ArrayObject $log): void {
                $container->bind(ServiceContract::class, Service::class);
                $container->resolving(Service::class, fn () => $log->append('resolving'));
            },
            ServiceContract::class,
            [],
            ['resolving'],
        ];

        yield 'a class built with parameters' => [
            function (Container $container, ArrayObject $log): void {
                $container->afterResolving(Page::class, fn () => $log->append('after resolving'));
            },
            Page::class,
            ['perPage' => 15],
            ['after resolving'],
        ];

        yield 'a class bound for one built with parameters' => [
            function (Container $container): void {
                $container->bind(Page::class, CustomPage::class);
            },
            Page::class,
            ['perPage' => 15],
            [],
        ];

        yield 'a singleton built with parameters' => [
            function (Container $container): void {
                $container->singleton('page', fn (Container $container, array $parameters) => new Page($parameters['perPage']));
            },
            'page',
            ['perPage' => 15],
            [],
        ];

        yield 'a transient class' => [
            function (): void {
            },
            Record::class,
            [],
            [],
        ];

        yield 'a self-building class' => [
            function (): void {
            },
            Assembled::class,
            [],
            [],
        ];

        yield 'a binding with a before-resolving callback' => [
            function (Container $container, ArrayObject $log): void {
                $container->bind('service', fn () => new Service);
                $container->beforeResolving('service', fn () => $log->append('before resolving'));
            },
            'service',
            [],
            ['before resolving'],
        ];

        yield 'a binding with an extender' => [
            function (Container $container, ArrayObject $log): void {
                $container->bind('service', fn () => new Service);
                $container->extend('service', function (Service $service) use ($log): Service {
                    $log->append('extended');

                    return $service;
                });
            },
            'service',
            [],
            ['extended'],
        ];

        yield 'a binding with a global resolving callback' => [
            function (Container $container, ArrayObject $log): void {
                $container->bind('service', fn () => new Service);
                $container->resolving(fn () => $log->append('resolving'));
            },
            'service',
            [],
            ['resolving'],
        ];
    }

    public function testRememberedParameterizedBuildsUseCurrentParameters(): void
    {
        $container = new Container;
        $container->singleton('page', fn (Container $container, array $parameters) => new Page($parameters['perPage']));

        $first = $container->make(Page::class, ['perPage' => 15]);
        $second = $container->make(Page::class, ['perPage' => 30]);
        $this->assertSame(15, $first->perPage);
        $this->assertSame(30, $second->perPage);

        $firstBound = $container->make('page', ['perPage' => 15]);
        $secondBound = $container->make('page', ['perPage' => 30]);
        $this->assertSame(15, $firstBound->perPage);
        $this->assertSame(30, $secondBound->perPage);
    }

    public function testEachKindOfResolutionIsRememberedOnItsOwn(): void
    {
        $container = new Container;
        $container->singleton('page', fn (Container $container, array $parameters) => new Page($parameters['perPage'] ?? 50));
        $container->bind('service', Service::class);
        $container->make('page', ['perPage' => 15]);
        $container->make('page', ['perPage' => 15]);
        $container->make('service');
        $container->make('service');

        // Without parameters the singleton is shared, and so is the class when it is resolved by its own name.
        $this->assertSame($container->make('page'), $container->make('page'));
        $this->assertSame($container->make(Service::class), $container->make(Service::class));
    }

    public function testAContextualBindingAppliesToAServiceResolvedOnItsOwnBefore(): void
    {
        $container = new Container;
        $container->bind(ServiceContract::class, Service::class);
        $container->bind(Consumer::class);
        $container->when(Consumer::class)->needs(ServiceContract::class)->give(Other::class);
        $container->make(ServiceContract::class);
        $container->make(ServiceContract::class);

        $this->assertInstanceOf(Other::class, $container->make(Consumer::class)->service);
        $this->assertInstanceOf(Other::class, $container->make(Consumer::class)->service);
        $this->assertInstanceOf(Service::class, $container->make(ServiceContract::class));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testLateAliasesKeepContextualBindingsOnWarmLookups(bool $shared): void
    {
        $container = new Container;
        $container->bind('service', static fn (): Service => new Service, $shared);
        $container->when(Consumer::class)->needs(ServiceContract::class)->give(Other::class);
        $container->alias('service', 'client');
        $container->alias('client', ServiceContract::class);

        $container->make(ServiceContract::class);
        $container->make(ServiceContract::class);
        $this->assertInstanceOf(Other::class, $container->build(Consumer::class)->service);
        $this->assertInstanceOf(Service::class, $container->make('service'));

        $container->flush();
        $this->assertInstanceOf(Other::class, $container->build(Consumer::class)->service);
    }

    public function testAContextualBindingAddedLaterIsUsed(): void
    {
        $container = new Container;
        $container->bind(ServiceContract::class, Service::class);
        $container->bind(Consumer::class);
        $container->make(Consumer::class);
        $container->make(Consumer::class);

        $container->when(Consumer::class)->needs(ServiceContract::class)->give(Other::class);

        $this->assertInstanceOf(Other::class, $container->make(Consumer::class)->service);

        $override = new Service;
        $this->assertSame($override, $container->make(Consumer::class, ['service' => $override])->service);
    }

    public function testOptionalDependenciesHonorACustomLookupWithoutContextualRegistrations(): void
    {
        $container = new class extends Container {
            /**
             * Supply the service without registering a binding.
             */
            protected function findInContextualBindings(string $abstract): ?string
            {
                return $abstract === ServiceContract::class ? Other::class : null;
            }
        };

        $this->assertInstanceOf(Other::class, $container->make(OptionalConsumer::class)->service);
        $this->assertInstanceOf(Other::class, $container->call(static fn (?ServiceContract $service = null): ?ServiceContract => $service));
    }

    public function testPrimitiveLookupHonorsACustomContainerWithoutContextualRegistrations(): void
    {
        $container = new class extends CountingContainer {
            /**
             * Supply a different page size on each build.
             */
            protected function getContextualConcrete(string $abstract): mixed
            {
                return $abstract === '$perPage' ? ++$this->calls : parent::getContextualConcrete($abstract);
            }
        };
        $container->bind(Page::class);

        $this->assertSame(1, $container->make(Page::class)->perPage);
        $this->assertSame(2, $container->make(Page::class)->perPage);
    }

    /**
     * @param Closure(Container): void $change
     */
    #[DataProvider('changeProvider')]
    public function testAChangedBindingIsUsed(Closure $change): void
    {
        $container = $this->container();

        $change($container);

        $this->assertInstanceOf(Other::class, $container->make('service'));
    }

    /**
     * @return iterable<string, array{Closure(Container): void}>
     */
    public static function changeProvider(): iterable
    {
        yield 'bind()' => [fn (Container $container) => $container->bind('service', fn () => new Other)];
        yield 'singleton()' => [fn (Container $container) => $container->singleton('service', fn () => new Other)];
        yield 'scoped()' => [fn (Container $container) => $container->scoped('service', fn () => new Other)];
        yield 'instance()' => [fn (Container $container) => $container->instance('service', new Other)];
        yield 'extend()' => [fn (Container $container) => $container->extend('service', fn () => new Other)];
    }

    public function testAnExtenderAddedToAResolvedScopedServiceAppliesToBuildsWithParameters(): void
    {
        $container = new Container;
        $container->scoped('service', fn () => new Service);
        $container->make('service');
        $container->make('service', ['fresh' => true]);
        $container->make('service', ['fresh' => true]);

        $container->extend('service', fn () => new Other);

        $this->assertInstanceOf(Other::class, $container->make('service', ['fresh' => true]));
    }

    #[TestWith([false], 'direct extender')]
    #[TestWith([true], 'extender via mid-build alias')]
    public function testAnExtenderRegisteredDuringAWarmedBuildAppliesToTheCurrentObject(bool $viaAlias): void
    {
        $container = new Container;
        $container->bind('decorated', fn () => new Service);
        $container->extend('unrelated', fn (mixed $instance): mixed => $instance);
        $container->afterResolving(Unrelated::class, static function (Unrelated $plugin, Container $container) use ($viaAlias): void {
            if ($viaAlias) {
                $container->alias('decorated', 'client');
                $container->extend('decorated', fn (): Other => new Other);

                return;
            }

            $container->extend('client', fn (): Other => new Other);
        });
        $container->bind('client', static function (Container $container, array $options): Service {
            if ($options['plugin'] ?? false) {
                $container->make(Unrelated::class);
            }

            return new Service;
        });

        $this->assertInstanceOf(Service::class, $container->makeWith('client', ['plugin' => false]));
        $this->assertInstanceOf(Other::class, $container->makeWith('client', ['plugin' => true]));
        $this->assertInstanceOf(Other::class, $container->makeWith('client', ['plugin' => false]));
    }

    public function testAFlushedContainerNoLongerBuildsTheBinding(): void
    {
        $container = $this->container();

        $container->flush();

        $this->expectException(BindingResolutionException::class);

        $container->make('service');
    }

    #[TestWith(['beforeResolving', true])]
    #[TestWith(['beforeResolving', false])]
    #[TestWith(['resolving', true])]
    #[TestWith(['resolving', false])]
    #[TestWith(['afterResolving', true])]
    #[TestWith(['afterResolving', false])]
    public function testACallbackAddedLaterRunsOnEveryResolution(string $method, bool $typed): void
    {
        $container = new Container;
        $container->bind('service', fn () => new Service);
        // With a typed callback for another class, the container remembers that none applies to this one.
        $container->afterResolving(Unrelated::class, fn () => null);
        $container->make('service');
        $container->make('service');
        $calls = 0;
        $callback = function () use (&$calls): void {
            ++$calls;
        };

        $typed ? $container->{$method}('service', $callback) : $container->{$method}($callback);

        $container->make('service');
        $container->make('service');

        $this->assertSame(2, $calls);
    }

    public function testABindingThatReplacesItselfIsNotRemembered(): void
    {
        $container = new Container;
        $container->bind('service', function (Container $container): Service {
            $container->bind('service', fn () => new Other);

            return new Service;
        });

        $this->assertInstanceOf(Service::class, $container->make('service'));
        $this->assertInstanceOf(Other::class, $container->make('service'));
    }

    public function testAnInstanceSetByAResolvingCallbackIsReturned(): void
    {
        $container = new Container;
        $container->bind('service', fn () => new Service);
        $container->resolving('service', function (Service $service, Container $container): void {
            $container->instance('service', new Other);
        });

        $this->assertInstanceOf(Service::class, $container->make('service'));
        $this->assertInstanceOf(Other::class, $container->make('service'));
    }

    public function testATypedCallbackRunsForTheClassEachResolutionReturns(): void
    {
        $container = new Container;
        $returnsOther = false;
        $container->bind('service', function () use (&$returnsOther): ServiceContract {
            return $returnsOther ? new Other : new Service;
        });
        $calls = 0;
        $container->resolving(Other::class, function () use (&$calls): void {
            ++$calls;
        });
        $container->make('service');
        $container->make('service');

        $returnsOther = true;
        $container->make('service');

        $this->assertSame(1, $calls);
    }

    public function testATransientResolutionDoesNotChangeTheLifetimeOfAClass(): void
    {
        $container = new Container;

        $container->makeTransient(Service::class);

        $this->assertSame($container->make(Service::class), $container->make(Service::class));
    }

    public function testABindAttributeAppliesOnceTheEnvironmentIsKnown(): void
    {
        $container = new Container;
        $container->make(Environmental::class);
        $container->make(Environmental::class);

        $container->resolveEnvironmentUsing(fn (): bool => true);

        $this->assertInstanceOf(Other::class, $container->make(Environmental::class));
    }

    public function testACycleBetweenRememberedBindingsIsReportedInFull(): void
    {
        $container = new StateInspectingContainer;
        $cyclic = false;
        $container->bind('first', function (Container $container) use (&$cyclic): mixed {
            return $cyclic ? $container->make('second') : new Service;
        });
        $container->bind('second', fn (Container $container) => $container->make('first'));
        $container->make('second');
        $container->make('second');

        $cyclic = true;

        try {
            $container->make('first');

            $this->fail('Expected the cycle to be reported.');
        } catch (CircularDependencyException $exception) {
            $this->assertSame(['first', 'second', 'first'], $exception->getDependencyChain());
        }

        $this->assertSame([[], [], [], 0], $container->resolutionStacks());

        $cyclic = false;

        $this->assertInstanceOf(Service::class, $container->make('first'));
    }

    /**
     * @param Closure(): CountingContainer $factory
     */
    #[DataProvider('customizedContainerProvider')]
    public function testAContainerClassThatCustomizesAStepHasItCalledOnEveryResolution(Closure $factory): void
    {
        $container = $factory();
        // An extender and a typed callback for another service, so those steps run at all.
        $container->bind('other', fn () => new Other);
        $container->extend('other', fn (Other $other) => $other);
        $container->afterResolving(Other::class, fn () => null);
        $container->make(Record::class);
        $container->make(Record::class);
        $calls = $container->calls;

        $container->make(Record::class);

        $this->assertGreaterThan($calls, $container->calls);
    }

    /**
     * @return iterable<string, array{Closure(): CountingContainer}>
     */
    public static function customizedContainerProvider(): iterable
    {
        yield 'build()' => [fn () => new BuildCountingContainer];

        yield 'getContextualConcrete()' => [fn () => new class extends CountingContainer {
            /**
             * Count contextual lookups even without registered bindings.
             */
            protected function getContextualConcrete(string $abstract): mixed
            {
                ++$this->calls;

                return parent::getContextualConcrete($abstract);
            }
        }];

        yield 'findInContextualBindings()' => [fn () => new class extends CountingContainer {
            /**
             * Count lookups for individual names.
             */
            protected function findInContextualBindings(string $abstract): mixed
            {
                ++$this->calls;

                return parent::findInContextualBindings($abstract);
            }
        }];

        yield 'getConcrete()' => [fn () => new class extends CountingContainer {
            protected function getConcrete(string $abstract): mixed
            {
                ++$this->calls;

                return parent::getConcrete($abstract);
            }
        }];

        yield 'isBuildable()' => [fn () => new class extends CountingContainer {
            protected function isBuildable(mixed $concrete, string $abstract): bool
            {
                ++$this->calls;

                return parent::isBuildable($concrete, $abstract);
            }
        }];

        yield 'isShared()' => [fn () => new class extends CountingContainer {
            public function isShared(string $abstract): bool
            {
                ++$this->calls;

                return parent::isShared($abstract);
            }
        }];

        yield 'isExplicitlyShared()' => [fn () => new class extends CountingContainer {
            protected function isExplicitlyShared(string $abstract): bool
            {
                ++$this->calls;

                return parent::isExplicitlyShared($abstract);
            }
        }];

        yield 'isScoped()' => [fn () => new ScopeCountingContainer];

        yield 'getScopedType()' => [fn () => new class extends CountingContainer {
            protected function getScopedType(ReflectionClass|string $reflection): ?string
            {
                ++$this->calls;

                return parent::getScopedType($reflection);
            }
        }];

        yield 'shouldCoordinateSharedResolution()' => [fn () => new class extends CountingContainer {
            protected function shouldCoordinateSharedResolution(string $abstract, mixed $concrete, bool $raiseEvents): bool
            {
                ++$this->calls;

                return parent::shouldCoordinateSharedResolution($abstract, $concrete, $raiseEvents);
            }
        }];

        yield 'getExtenders()' => [fn () => new class extends CountingContainer {
            protected function getExtenders(string $abstract): array
            {
                ++$this->calls;

                return parent::getExtenders($abstract);
            }
        }];

        yield 'fireCallbackArray()' => [fn () => new class extends CountingContainer {
            protected function fireCallbackArray(mixed $object, array $callbacks): void
            {
                ++$this->calls;

                parent::fireCallbackArray($object, $callbacks);
            }
        }];

        yield 'fireCallbacksForType()' => [fn () => new class extends CountingContainer {
            protected function fireCallbacksForType(string $abstract, mixed $object, array $callbacksPerType): void
            {
                ++$this->calls;

                parent::fireCallbacksForType($abstract, $object, $callbacksPerType);
            }
        }];

        yield 'fireAfterResolvingCallbacks()' => [fn () => new class extends CountingContainer {
            protected function fireAfterResolvingCallbacks(string $abstract, mixed $object): void
            {
                ++$this->calls;

                parent::fireAfterResolvingCallbacks($abstract, $object);
            }
        }];
    }

    public function testAContainerClassWithItsOwnScopeCheckIsAskedOnEveryScopedLookup(): void
    {
        $container = new ScopeCountingContainer;
        $container->scoped('service', fn () => new Service);
        $container->make('service');
        $container->make('service');
        $calls = $container->calls;

        $container->make('service');

        $this->assertGreaterThan($calls, $container->calls);
    }

    public function testBuildWithCallsTheBuildMethodOfAContainerClassThatDefinesOne(): void
    {
        $container = new BuildCountingContainer;

        $container->buildWith(Page::class, ['perPage' => 15]);

        $this->assertSame(1, $container->calls);
    }

    private function container(): Container
    {
        $container = new Container;
        $container->bind('service', fn () => new Service);

        // The first resolution finds that the binding is built fresh, and the second relies on that.
        $container->make('service');
        $container->make('service');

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

class Unrelated
{
}

class Page
{
    public function __construct(public int $perPage)
    {
    }
}

class CustomPage extends Page
{
}

class Record implements Transient
{
}

class Assembled implements SelfBuilding
{
    public function __construct(public string $tag)
    {
    }

    public static function newInstance(): self
    {
        return new self('assembled');
    }
}

#[Bind(Other::class)]
class Environmental implements Transient
{
}

class Consumer
{
    public function __construct(public ServiceContract $service)
    {
    }
}

class OptionalConsumer
{
    /**
     * Create a consumer with an optional service.
     */
    public function __construct(public ?ServiceContract $service = null)
    {
    }
}

class StateInspectingContainer extends Container
{
    /**
     * @return array{list<string>, list<int|string>, list<array<array-key, mixed>>, int}
     */
    public function resolutionStacks(): array
    {
        $state = $this->getOrCreateResolutionState();

        return [$state->resolvingStack, $state->buildStack, $state->parameterOverrides, $state->depth];
    }
}

abstract class CountingContainer extends Container
{
    public int $calls = 0;
}

class ScopeCountingContainer extends CountingContainer
{
    public function isScoped(string $abstract): bool
    {
        ++$this->calls;

        return parent::isScoped($abstract);
    }
}

class BuildCountingContainer extends CountingContainer
{
    public function build(Closure|string $concrete): mixed
    {
        ++$this->calls;

        return parent::build($concrete);
    }
}
