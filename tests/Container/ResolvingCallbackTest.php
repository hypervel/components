<?php

declare(strict_types=1);

namespace Hypervel\Tests\Container;

use Hypervel\Container\Container;
use Hypervel\Container\EntryNotFoundException;
use Hypervel\Contracts\Container\CircularDependencyException;
use Hypervel\Tests\TestCase;
use ReflectionProperty;
use RuntimeException;
use stdClass;

use function array_keys;
use function spl_autoload_register;
use function spl_autoload_unregister;

class ResolvingCallbackTest extends TestCase
{
    public function testResolvingCallbacksAreCalledForSpecificAbstracts(): void
    {
        $container = new Container;
        $container->resolving('foo', function ($object) {
            return $object->name = 'taylor';
        });
        $container->bind('foo', function () {
            return new stdClass;
        });
        $instance = $container->make('foo');

        $this->assertSame('taylor', $instance->name);
    }

    public function testResolvingCallbacksAreCalled(): void
    {
        $container = new Container;
        $container->resolving(function ($object) {
            return $object->name = 'taylor';
        });
        $container->bind('foo', function () {
            return new stdClass;
        });
        $instance = $container->make('foo');

        $this->assertSame('taylor', $instance->name);
    }

    public function testResolvingCallbacksAreCalledForType(): void
    {
        $container = new Container;
        $container->resolving(stdClass::class, function ($object) {
            return $object->name = 'taylor';
        });
        $container->bind('foo', function () {
            return new stdClass;
        });
        $instance = $container->make('foo');

        $this->assertSame('taylor', $instance->name);
    }

    public function testResolvingCallbacksShouldBeFiredWhenCalledWithAliases(): void
    {
        $container = new Container;
        $container->alias(stdClass::class, 'std');
        $container->resolving('std', function ($object) {
            return $object->name = 'taylor';
        });
        $container->bind('foo', function () {
            return new stdClass;
        });
        $instance = $container->make('foo');

        $this->assertSame('taylor', $instance->name);
    }

    public function testResolvingCallbacksAreCalledOnceForImplementation(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);
        // Bind concrete explicitly to prevent auto-singleton, ensuring callbacks
        // fire on every make() — auto-singletoned classes return from cache.
        $container->bind(ResolvingImplementationStub::class);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(2, $callCounter);
    }

    public function testGlobalResolvingCallbacksAreCalledOnceForImplementation(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(2, $callCounter);
    }

    public function testResolvingCallbacksAreCalledOnceForSingletonConcretes(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);
        $container->bind(ResolvingImplementationStub::class);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(2, $callCounter);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(3, $callCounter);
    }

    public function testResolvingCallbacksCanStillBeAddedAfterTheFirstResolution(): void
    {
        $container = new Container;

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);
        // Bind concrete explicitly to prevent auto-singleton, ensuring callbacks
        // fire on every make() — auto-singletoned classes return from cache.
        $container->bind(ResolvingImplementationStub::class);

        $container->make(ResolvingImplementationStub::class);

        $callCounter = 0;
        $container->resolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);
    }

    public function testResolvingCallbacksAddedAfterTheirTypeWasResolvedAreCalled(): void
    {
        $container = new Container;
        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $calls = [];
        $container->resolving(ResolvingContractStub::class, function () use (&$calls): void {
            $calls[] = 'one';
        });
        $container->make(ResolvingContractStub::class);

        $container->resolving(ResolvingImplementationStub::class, function () use (&$calls): void {
            $calls[] = 'two';
        });
        $calls = [];
        $container->make(ResolvingContractStub::class);

        $this->assertSame(['one', 'two'], $calls);
    }

    public function testAfterResolvingCallbacksAddedAfterTheirTypeWasResolvedAreCalled(): void
    {
        $container = new Container;
        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $calls = [];
        $container->afterResolving(ResolvingContractStub::class, function () use (&$calls): void {
            $calls[] = 'one';
        });
        $container->make(ResolvingContractStub::class);

        $container->afterResolving(ResolvingImplementationStub::class, function () use (&$calls): void {
            $calls[] = 'two';
        });
        $calls = [];
        $container->make(ResolvingContractStub::class);

        $this->assertSame(['one', 'two'], $calls);
    }

    public function testCallbacksAreMatchedAgainstEachResolvedClass(): void
    {
        $container = new Container;

        $resolved = [];
        $container->afterResolving(ResolvingImplementationStubTwo::class, function (object $object) use (&$resolved): void {
            $resolved[] = $object::class;
        });

        $container->bind('stub', ResolvingImplementationStub::class);
        $container->make('stub');
        $container->bind('stub', ResolvingImplementationStubTwo::class);
        $container->make('stub');

        $this->assertSame([ResolvingImplementationStubTwo::class], $resolved);
    }

    public function testResolvingCallbacksAreCanceledWhenInterfaceGetsBoundToSomeOtherConcrete(): void
    {
        $container = new Container;

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $callCounter = 0;
        $container->resolving(ResolvingImplementationStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(1, $callCounter);

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStubTwo::class);
        $container->make(ResolvingContractStub::class);
        $this->assertEquals(1, $callCounter);
    }

    public function testResolvingCallbacksAreCalledOnceForStringAbstractions(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving('foo', function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind('foo', ResolvingImplementationStub::class);

        $container->make('foo');
        $this->assertEquals(1, $callCounter);

        $container->make('foo');
        $this->assertEquals(2, $callCounter);
    }

    public function testResolvingCallbacksForConcretesAreCalledOnceForStringAbstractions(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingImplementationStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind('foo', ResolvingImplementationStub::class);
        $container->bind('bar', ResolvingImplementationStub::class);
        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make('foo');
        $this->assertEquals(2, $callCounter);

        $container->make('bar');
        $this->assertEquals(3, $callCounter);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(4, $callCounter);
    }

    public function testResolvingCallbacksAreCalledOnceForImplementation2(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, function () {
            return new ResolvingImplementationStub;
        });
        // Bind concrete explicitly to prevent auto-singleton, ensuring callbacks
        // fire on every make() — auto-singletoned classes return from cache.
        $container->bind(ResolvingImplementationStub::class);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(2, $callCounter);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(3, $callCounter);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(4, $callCounter);
    }

    public function testRebindingDoesNotAffectResolvingCallbacks(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);
        $container->bind(ResolvingContractStub::class, function () {
            return new ResolvingImplementationStub;
        });
        // Bind concrete explicitly to prevent auto-singleton, ensuring callbacks
        // fire on every make() — auto-singletoned classes return from cache.
        $container->bind(ResolvingImplementationStub::class);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(2, $callCounter);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(3, $callCounter);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(4, $callCounter);
    }

    public function testParametersPassedIntoResolvingCallbacks(): void
    {
        $container = new Container;

        $container->resolving(ResolvingContractStub::class, function ($obj, $app) use ($container) {
            $this->assertInstanceOf(ResolvingContractStub::class, $obj);
            $this->assertInstanceOf(ResolvingImplementationStubTwo::class, $obj);
            $this->assertSame($container, $app);
        });

        $container->afterResolving(ResolvingContractStub::class, function ($obj, $app) use ($container) {
            $this->assertInstanceOf(ResolvingContractStub::class, $obj);
            $this->assertInstanceOf(ResolvingImplementationStubTwo::class, $obj);
            $this->assertSame($container, $app);
        });

        $container->afterResolving(function ($obj, $app) use ($container) {
            $this->assertInstanceOf(ResolvingContractStub::class, $obj);
            $this->assertInstanceOf(ResolvingImplementationStubTwo::class, $obj);
            $this->assertSame($container, $app);
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStubTwo::class);
        $container->make(ResolvingContractStub::class);
    }

    public function testResolvingCallbacksAreCallWhenRebindHappens(): void
    {
        $container = new Container;

        $resolvingCallCounter = 0;
        $container->resolving(ResolvingContractStub::class, function () use (&$resolvingCallCounter) {
            ++$resolvingCallCounter;
        });

        $rebindCallCounter = 0;
        $container->rebinding(ResolvingContractStub::class, function () use (&$rebindCallCounter) {
            ++$rebindCallCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(1, $resolvingCallCounter);
        $this->assertEquals(0, $rebindCallCounter);

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStubTwo::class);
        $this->assertEquals(2, $resolvingCallCounter);
        $this->assertEquals(1, $rebindCallCounter);

        $container->make(ResolvingImplementationStubTwo::class);
        $this->assertEquals(3, $resolvingCallCounter);
        $this->assertEquals(1, $rebindCallCounter);

        $container->bind(ResolvingContractStub::class, fn () => new ResolvingImplementationStubTwo);
        $this->assertEquals(4, $resolvingCallCounter);
        $this->assertEquals(2, $rebindCallCounter);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(5, $resolvingCallCounter);
        $this->assertEquals(2, $rebindCallCounter);
    }

    public function testResolvingCallbacksArentCalledWhenNoRebindingsAreRegistered(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(1, $callCounter);

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStubTwo::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingImplementationStubTwo::class);
        $this->assertEquals(2, $callCounter);

        $container->bind(ResolvingContractStub::class, fn () => new ResolvingImplementationStubTwo);
        $this->assertEquals(2, $callCounter);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(3, $callCounter);
    }

    public function testRebindingDoesNotAffectMultipleResolvingCallbacks(): void
    {
        $container = new Container;

        $callCounter = 0;

        $container->resolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->resolving(ResolvingImplementationStubTwo::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        // it should call the callback for interface
        $container->make(ResolvingContractStub::class);
        $this->assertEquals(1, $callCounter);

        // it should call the callback for interface
        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(2, $callCounter);

        // should call the callback for the interface it implements
        // plus the callback for ResolvingImplementationStubTwo.
        $container->make(ResolvingImplementationStubTwo::class);
        $this->assertEquals(4, $callCounter);
    }

    public function testResolvingCallbacksAreCalledForInterfaces(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $container->make(ResolvingContractStub::class);

        $this->assertEquals(1, $callCounter);
    }

    public function testResolvingCallbacksAreCalledForConcretesWhenAttachedOnInterface(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingImplementationStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(2, $callCounter);
    }

    public function testResolvingCallbacksAreCalledForConcretesWhenAttachedOnConcretes(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingImplementationStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(2, $callCounter);
    }

    public function testResolvingCallbacksAreCalledForConcretesWithNoBinding(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingImplementationStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        // Bind concrete explicitly to prevent auto-singleton, ensuring callbacks
        // fire on every make() — auto-singletoned classes return from cache.
        $container->bind(ResolvingImplementationStub::class);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);
        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(2, $callCounter);
    }

    public function testResolvingCallbacksAreCalledForInterFacesWithNoBinding(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->resolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        // Bind concrete explicitly to prevent auto-singleton, ensuring callbacks
        // fire on every make() — auto-singletoned classes return from cache.
        $container->bind(ResolvingImplementationStub::class);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(2, $callCounter);
    }

    public function testAfterResolvingCallbacksAreCalledOnceForImplementation(): void
    {
        $container = new Container;

        $callCounter = 0;
        $container->afterResolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);

        $container->make(ResolvingContractStub::class);
        $this->assertEquals(2, $callCounter);
    }

    public function testBeforeResolvingCallbacksAreCalled(): void
    {
        // Given a call counter initialized to zero.
        $container = new Container;
        $callCounter = 0;

        // And a contract/implementation stub binding.
        $container->bind(ResolvingContractStub::class, ResolvingImplementationStub::class);

        // When we add a before resolving callback that increment the counter by one.
        $container->beforeResolving(ResolvingContractStub::class, function () use (&$callCounter) {
            ++$callCounter;
        });

        // Then resolving the implementation stub increases the counter by one.
        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);

        // And resolving the contract stub increases the counter by one.
        $container->make(ResolvingContractStub::class);
        $this->assertEquals(2, $callCounter);
    }

    public function testGlobalBeforeResolvingCallbacksAreCalled(): void
    {
        // Given a call counter initialized to zero.
        $container = new Container;
        $callCounter = 0;

        // When we add a global before resolving callback that increment that counter by one.
        $container->beforeResolving(function () use (&$callCounter) {
            ++$callCounter;
        });

        // Then resolving anything increases the counter by one.
        $container->make(ResolvingImplementationStub::class);
        $this->assertEquals(1, $callCounter);
    }

    public function testBeforeResolvingCallbacksRegisteredAfterResolvingAreCalled(): void
    {
        $container = new Container;
        $calls = [];

        $container->beforeResolving(ResolvingContractStub::class, function () use (&$calls): void {
            $calls[] = 'contract';
        });

        $container->make(ResolvingImplementationStub::class);
        $this->assertSame(['contract'], $calls);

        $container->beforeResolving(ResolvingImplementationStub::class, function () use (&$calls): void {
            $calls[] = 'implementation';
        });
        $container->beforeResolving(ResolvingContractStub::class, function () use (&$calls): void {
            $calls[] = 'contract again';
        });

        $calls = [];
        $container->make(ResolvingImplementationStub::class);
        $this->assertSame(['contract', 'contract again', 'implementation'], $calls);

        $calls = [];
        $container->make(ResolvingImplementationStubTwo::class);
        $this->assertSame(['contract', 'contract again'], $calls);
    }

    public function testBeforeResolvingCallbacksForTypesDoNotAutoloadTheSameAbstractTwice(): void
    {
        $container = new Container;
        $container->singleton('config', fn () => new stdClass);
        $container->beforeResolving(ResolvingContractStub::class, function (): void {
            $this->fail('The callback should not be called for an unrelated abstract.');
        });

        $autoloaded = [];
        $autoloader = function (string $class) use (&$autoloaded): void {
            $autoloaded[] = $class;
        };

        spl_autoload_register($autoloader);

        try {
            $container->make('config');
            $container->make('config');
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertSame(['config'], $autoloaded);
    }

    public function testMissingAbstractsAreNotRememberedForBeforeResolvingCallbacks(): void
    {
        $container = new Container;
        $container->beforeResolving(ResolvingContractStub::class, function (): void {
        });
        $container->make(ResolvingImplementationStub::class);

        try {
            $container->get('missing');
            $this->fail('The missing service should not resolve.');
        } catch (EntryNotFoundException) {
        }

        $this->assertSame(
            [ResolvingImplementationStub::class],
            array_keys((new ReflectionProperty($container, 'beforeResolvingTypes'))->getValue($container))
        );
    }

    public function testCallbacksFireInDeterministicOrderAcrossBuckets(): void
    {
        $container = new Container;
        $order = [];

        $container->resolving(function () use (&$order) {
            $order[] = 'global.resolving';
        });

        $container->resolving(stdClass::class, function () use (&$order) {
            $order[] = 'type.resolving';
        });

        $container->resolving('foo', function () use (&$order) {
            $order[] = 'concrete.resolving';
        });

        $container->afterResolving(function () use (&$order) {
            $order[] = 'global.after';
        });

        $container->afterResolving(stdClass::class, function () use (&$order) {
            $order[] = 'type.after';
        });

        $container->afterResolving('foo', function () use (&$order) {
            $order[] = 'concrete.after';
        });

        $container->bind('foo', fn () => new stdClass);
        $container->make('foo');

        $this->assertSame([
            'global.resolving',
            'type.resolving',
            'concrete.resolving',
            'global.after',
            'type.after',
            'concrete.after',
        ], $order);
    }

    public function testScopedCallbackFailureRollsBackPublishedValue(): void
    {
        $container = new Container;
        $constructions = 0;
        $shouldFail = true;

        $container->scoped('service', function () use (&$constructions) {
            $service = new stdClass;
            $service->construction = ++$constructions;

            return $service;
        });
        $container->resolving('service', function () use (&$shouldFail): void {
            if ($shouldFail) {
                $shouldFail = false;

                throw new RuntimeException('callback failed');
            }
        });

        try {
            $container->make('service');
            $this->fail('Expected the resolving callback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('callback failed', $exception->getMessage());
        }

        $resolved = $container->make('service');

        $this->assertSame(2, $resolved->construction);
        $this->assertSame($resolved, $container->make('service'));
    }

    public function testCircularCallbackFailureRollsBackPublishedValue(): void
    {
        $container = new Container;
        $constructions = 0;

        $container->singleton('service', function () use (&$constructions) {
            $service = new stdClass;
            $service->construction = ++$constructions;

            return $service;
        });
        $container->resolving('service', fn () => $container->make(ResolvingCircularA::class));

        try {
            $container->make('service');
            $this->fail('Expected the resolving callback to expose a circular dependency.');
        } catch (CircularDependencyException $exception) {
            $this->assertSame([
                ResolvingCircularA::class,
                ResolvingCircularB::class,
                ResolvingCircularA::class,
            ], $exception->getDependencyChain());
        }

        try {
            $container->make('service');
        } catch (CircularDependencyException) {
            // A second construction proves the first failed value was not retained.
        }

        $this->assertSame(2, $constructions);
    }

    public function testAutoSingletonCallbackFailureRollsBackPublishedValue(): void
    {
        $container = new Container;
        $shouldFail = true;
        ResolvingAutoSingletonStub::$constructions = 0;

        try {
            $container->resolving(ResolvingAutoSingletonStub::class, function () use (&$shouldFail): void {
                if ($shouldFail) {
                    $shouldFail = false;

                    throw new RuntimeException('callback failed');
                }
            });

            try {
                $container->make(ResolvingAutoSingletonStub::class);
                $this->fail('Expected the resolving callback to fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame('callback failed', $exception->getMessage());
            }

            $resolved = $container->make(ResolvingAutoSingletonStub::class);

            $this->assertSame(2, ResolvingAutoSingletonStub::$constructions);
            $this->assertSame($resolved, $container->make(ResolvingAutoSingletonStub::class));
        } finally {
            ResolvingAutoSingletonStub::$constructions = 0;
        }
    }

    public function testExplicitReplacementSurvivesLaterCallbackFailure(): void
    {
        $container = new Container;
        $replacement = new stdClass;
        $container->singleton('service', fn () => new stdClass);
        $container->resolving('service', function () use ($container, $replacement): void {
            $container->instance('service', $replacement);
        });
        $container->resolving('service', fn () => throw new RuntimeException('callback failed'));

        try {
            $container->make('service');
            $this->fail('Expected the resolving callback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('callback failed', $exception->getMessage());
        }

        $this->assertSame($replacement, $container->make('service'));
    }
}

interface ResolvingContractStub
{
}

class ResolvingImplementationStub implements ResolvingContractStub
{
}

class ResolvingImplementationStubTwo implements ResolvingContractStub
{
}

class ResolvingAutoSingletonStub
{
    public static int $constructions = 0;

    public function __construct()
    {
        ++self::$constructions;
    }
}

class ResolvingCircularA
{
    public function __construct(ResolvingCircularB $dependency)
    {
    }
}

class ResolvingCircularB
{
    public function __construct(ResolvingCircularA $dependency)
    {
    }
}
