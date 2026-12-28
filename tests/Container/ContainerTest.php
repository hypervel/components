<?php

declare(strict_types=1);

namespace Hypervel\Tests\Container\ContainerTest;

use ArrayObject;
use Attribute;
use Closure;
use Hypervel\Container\Attributes\Bind;
use Hypervel\Container\Attributes\Scoped;
use Hypervel\Container\Attributes\Singleton;
use Hypervel\Container\Container;
use Hypervel\Container\EntryNotFoundException;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Container\CircularDependencyException;
use Hypervel\Contracts\Container\ContextualAttribute;
use Hypervel\Contracts\Container\ExecutionScopedAttribute;
use Hypervel\Contracts\Container\SelfBuilding;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Foundation\Application;
use Hypervel\Tests\Container\Fixtures\BindBeforeBindWhenInterface;
use Hypervel\Tests\Container\Fixtures\BindBeforeConcrete;
use Hypervel\Tests\Container\Fixtures\BindFallbackConcrete;
use Hypervel\Tests\Container\Fixtures\BindWhenAndBindInterface;
use Hypervel\Tests\Container\Fixtures\BindWhenCondition;
use Hypervel\Tests\Container\Fixtures\BindWhenConditionalConcrete;
use Hypervel\Tests\Container\Fixtures\BindWhenConditionalInterface;
use Hypervel\Tests\Container\Fixtures\BindWhenFallbackInterface;
use Hypervel\Tests\Container\Fixtures\BindWhenInterface;
use Hypervel\Tests\Container\Fixtures\BindWhenMaterializedConcrete;
use Hypervel\Tests\Container\Fixtures\BindWhenMaterializedInterface;
use Hypervel\Tests\Container\Fixtures\BindWhenNoMatchInterface;
use Hypervel\Tests\Container\Fixtures\BindWhenScopedInterface;
use Hypervel\Tests\Container\Fixtures\BindWhenSingletonConcrete;
use Hypervel\Tests\Container\Fixtures\BindWhenSingletonInterface;
use Hypervel\Tests\Container\Fixtures\BindWhenState;
use Hypervel\Tests\Container\Fixtures\BindWhenTrueConcrete;
use Hypervel\Tests\Container\Fixtures\BindWhenWinsConcrete;
use Hypervel\Tests\Container\Fixtures\FirstWildcardConcrete;
use Hypervel\Tests\Container\Fixtures\MultipleWildcardBindInterface;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerExceptionInterface;
use ReflectionProperty;
use stdClass;
use Swoole\Coroutine\CanceledException;
use TypeError;
use WeakReference;

use function count;
use function Hypervel\Coroutine\parallel;
use function in_array;
use function spl_object_id;
use function usleep;

require_once __DIR__ . '/Fixtures/ContainerBindWhenFixtures.php';

class ContainerTest extends TestCase
{
    public function testContainerSingleton(): void
    {
        $container = Container::setInstance(new Container);

        $this->assertSame($container, Container::getInstance());

        Container::setInstance(null);

        $container2 = Container::getInstance();

        $this->assertInstanceOf(Container::class, $container2);
        $this->assertNotSame($container, $container2);
    }

    public function testContainerSingletonIsSharedAcrossInheritanceHierarchy(): void
    {
        $application = new Application;

        Container::setInstance($application);

        $this->assertSame($application, Container::getInstance());
        $this->assertSame($application, Application::getInstance());
    }

    public function testClosureResolution(): void
    {
        $container = new Container;
        $container->bind('name', function () {
            return 'Taylor';
        });
        $this->assertSame('Taylor', $container->make('name'));
    }

    public function testAbstractCanBeBoundFromConcreteReturnType(): void
    {
        $container = new Container;
        $container->bind(function (): IContainerContractStub|ContainerImplementationStub {
            return new ContainerImplementationStub;
        });
        $container->singleton(function (): ContainerConcreteStub {
            return new ContainerConcreteStub;
        });

        $this->assertInstanceOf(
            IContainerContractStub::class,
            $container->make(IContainerContractStub::class)
        );

        $this->assertTrue($container->isShared(ContainerConcreteStub::class));
    }

    public function testBindIfDoesntRegisterIfServiceAlreadyRegistered(): void
    {
        $container = new Container;
        $container->bind('name', function () {
            return 'Taylor';
        });
        $container->bindIf('name', function () {
            return 'Dayle';
        });

        $this->assertSame('Taylor', $container->make('name'));
    }

    public function testBindIfDoesRegisterIfServiceNotRegisteredYet(): void
    {
        $container = new Container;
        $container->bind('surname', function () {
            return 'Taylor';
        });
        $container->bindIf('name', function () {
            return 'Dayle';
        });

        $this->assertSame('Dayle', $container->make('name'));
    }

    public function testBindIfWithClosureRegistersOnlyUnboundReturnTypes(): void
    {
        $container = new Container;
        $container->bind(IContainerContractStub::class, ContainerImplementationStubTwo::class);

        $container->bindIf(function (): IContainerContractStub|ContainerImplementationStub {
            return new ContainerImplementationStub;
        });

        $this->assertInstanceOf(ContainerImplementationStubTwo::class, $container->make(IContainerContractStub::class));
        $this->assertInstanceOf(ContainerImplementationStub::class, $container->make(ContainerImplementationStub::class));
    }

    public function testSingletonIfDoesntRegisterIfBindingAlreadyRegistered(): void
    {
        $container = new Container;
        $container->singleton('class', function () {
            return new stdClass;
        });
        $firstInstantiation = $container->make('class');
        $container->singletonIf('class', function () {
            return new ContainerConcreteStub;
        });
        $secondInstantiation = $container->make('class');
        $this->assertSame($firstInstantiation, $secondInstantiation);
    }

    public function testSingletonIfDoesRegisterIfBindingNotRegisteredYet(): void
    {
        $container = new Container;
        $container->singleton('class', function () {
            return new stdClass;
        });
        $container->singletonIf('otherClass', function () {
            return new ContainerConcreteStub;
        });
        $firstInstantiation = $container->make('otherClass');
        $secondInstantiation = $container->make('otherClass');
        $this->assertSame($firstInstantiation, $secondInstantiation);
    }

    public function testSingletonIfWithClosureRegistersSharedReturnType(): void
    {
        $container = new Container;
        $container->singletonIf(fn (): ContainerConcreteStub => new ContainerConcreteStub);

        $this->assertSame(
            $container->make(ContainerConcreteStub::class),
            $container->make(ContainerConcreteStub::class),
        );
    }

    public function testSharedClosureResolution(): void
    {
        $container = new Container;
        $container->singleton('class', function () {
            return new stdClass;
        });
        $firstInstantiation = $container->make('class');
        $secondInstantiation = $container->make('class');
        $this->assertSame($firstInstantiation, $secondInstantiation);
    }

    public function testScopedClosureResolution(): void
    {
        $container = new Container;
        $container->scoped('class', function () {
            return new stdClass;
        });
        $firstInstantiation = $container->make('class');
        $secondInstantiation = $container->make('class');
        $this->assertSame($firstInstantiation, $secondInstantiation);
    }

    public function testScopedBindingsWithClosureReturnType(): void
    {
        $container = new Container;
        $container->scoped(fn (): stdClass => new stdClass);

        $first = $container->make(stdClass::class);
        $this->assertSame($first, $container->make(stdClass::class));

        $container->forgetScopedInstances();

        $this->assertNotSame($first, $container->make(stdClass::class));
    }

    public function testScopedIf(): void
    {
        $container = new Container;
        $container->scopedIf('class', function () {
            return 'foo';
        });
        $this->assertSame('foo', $container->make('class'));
        $container->scopedIf('class', function () {
            return 'bar';
        });
        $this->assertSame('foo', $container->make('class'));
        $this->assertNotSame('bar', $container->make('class'));
    }

    public function testScopedIfWithClosureRegistersScopedReturnType(): void
    {
        $container = new Container;
        $container->scopedIf(fn (): ContainerConcreteStub => new ContainerConcreteStub);

        $first = $container->make(ContainerConcreteStub::class);

        $this->assertSame($first, $container->make(ContainerConcreteStub::class));

        $container->forgetScopedInstances();

        $this->assertNotSame($first, $container->make(ContainerConcreteStub::class));
    }

    public function testScopedDoesNotRegisterDuplicateScopedInstances(): void
    {
        $container = new Container;
        $container->scoped('class', function (): stdClass {
            return new stdClass;
        });
        $container->scoped('class', function (): stdClass {
            return new stdClass;
        });

        $this->assertSame(['class' => true], (new ReflectionProperty($container, 'scopedInstances'))->getValue($container));
    }

    public function testScopedClosureResets(): void
    {
        $container = new Container;
        $container->scoped('class', function () {
            return new stdClass;
        });
        $firstInstantiation = $container->make('class');

        $container->forgetScopedInstances();

        $secondInstantiation = $container->make('class');
        $this->assertNotSame($firstInstantiation, $secondInstantiation);
    }

    public function testAutoConcreteResolution(): void
    {
        $container = new Container;
        $this->assertInstanceOf(ContainerConcreteStub::class, $container->make(ContainerConcreteStub::class));
    }

    public function testSharedConcreteResolution(): void
    {
        $container = new Container;
        $container->singleton(ContainerConcreteStub::class);

        $var1 = $container->make(ContainerConcreteStub::class);
        $var2 = $container->make(ContainerConcreteStub::class);
        $this->assertSame($var1, $var2);
    }

    public function testScopedConcreteResolutionResets(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);

        $var1 = $container->make(ContainerConcreteStub::class);

        $container->forgetScopedInstances();

        $var2 = $container->make(ContainerConcreteStub::class);

        $this->assertNotSame($var1, $var2);
    }

    public function testBindFailsLoudlyWithInvalidArgument(): void
    {
        $this->expectException(TypeError::class);
        $container = new Container;

        $concrete = new ContainerConcreteStub;
        $container->bind(ContainerConcreteStub::class, $concrete);
    }

    public function testAbstractToConcreteResolution(): void
    {
        $container = new Container;
        $container->bind(IContainerContractStub::class, ContainerImplementationStub::class);
        $class = $container->make(ContainerDependentStub::class);
        $this->assertInstanceOf(ContainerImplementationStub::class, $class->impl);
    }

    public function testNestedDependencyResolution(): void
    {
        $container = new Container;
        $container->bind(IContainerContractStub::class, ContainerImplementationStub::class);
        $class = $container->make(ContainerNestedDependentStub::class);
        $this->assertInstanceOf(ContainerDependentStub::class, $class->inner);
        $this->assertInstanceOf(ContainerImplementationStub::class, $class->inner->impl);
    }

    public function testContainerIsPassedToResolvers(): void
    {
        $container = new Container;
        $container->bind('something', function ($c) {
            return $c;
        });
        $c = $container->make('something');
        $this->assertSame($c, $container);
    }

    public function testAliases(): void
    {
        $container = new Container;
        $container->bind('foo', fn () => 'bar');
        $container->alias('foo', 'baz');
        $container->alias('baz', 'bat');
        $this->assertSame('bar', $container->make('foo'));
        $this->assertSame('bar', $container->make('baz'));
        $this->assertSame('bar', $container->make('bat'));
    }

    public function testAliasesWithArrayOfParameters(): void
    {
        $container = new Container;
        $container->bind('foo', function ($app, $config) {
            return $config;
        });
        $container->alias('foo', 'baz');
        $this->assertEquals([1, 2, 3], $container->make('baz', [1, 2, 3]));
    }

    public function testBindingsCanBeOverridden(): void
    {
        $container = new Container;
        $container->bind('foo', fn () => 'bar');
        $container->bind('foo', fn () => 'baz');
        $this->assertSame('baz', $container->make('foo'));
    }

    public function testBindingAnInstanceReturnsTheInstance(): void
    {
        $container = new Container;

        $bound = new stdClass;
        $resolved = $container->instance('foo', $bound);

        $this->assertSame($bound, $resolved);
    }

    public function testBindingAnInstanceAsShared(): void
    {
        $container = new Container;
        $bound = new stdClass;
        $container->instance('foo', $bound);
        $object = $container->make('foo');
        $this->assertSame($bound, $object);
    }

    public function testNullInstanceIsAResolvedSharedBinding(): void
    {
        $container = new Container;
        $container->instance('nullable', null);

        $this->assertTrue($container->bound('nullable'));
        $this->assertTrue($container->has('nullable'));
        $this->assertTrue($container->resolved('nullable'));
        $this->assertTrue($container->isShared('nullable'));
        $this->assertTrue($container->resolvedShared('nullable'));
        $this->assertNull($container->make('nullable'));
        $this->assertNull($container->get('nullable'));
    }

    public function testNullSingletonValueIsCached(): void
    {
        $container = new Container;
        $resolutions = 0;

        $container->singleton('nullable', function () use (&$resolutions) {
            ++$resolutions;

            return null;
        });

        $this->assertNull($container->make('nullable'));
        $this->assertNull($container->make('nullable'));
        $this->assertSame(1, $resolutions);
    }

    public function testNullInstanceCanBeExtended(): void
    {
        $container = new Container;
        $container->instance('nullable', null);

        $container->extend('nullable', fn ($value) => $value ?? 'extended');

        $this->assertSame('extended', $container->make('nullable'));
    }

    public function testRegisteredNullInstanceOverridesObjectDefault(): void
    {
        $container = new Container;
        $container->instance(ContainerObjectDefaultDependency::class, null);

        $resolved = $container->make(ContainerObjectDefaultConsumer::class);

        $this->assertNull($resolved->dependency);
    }

    public function testResolutionOfDefaultParameters(): void
    {
        $container = new Container;
        $instance = $container->make(ContainerDefaultValueStub::class);
        $this->assertInstanceOf(ContainerConcreteStub::class, $instance->stub);
        $this->assertSame('taylor', $instance->default);
    }

    public function testResolutionOfClassWithDefaultParameters(): void
    {
        $container = new Container;

        // Bind explicitly to prevent auto-singleton caching, since we need
        // a fresh instance after rebinding the dependency below.
        $container->bind(ContainerClassWithDefaultValueStub::class);

        $instance = $container->make(ContainerClassWithDefaultValueStub::class);
        $this->assertInstanceOf(ContainerConcreteStub::class, $instance->noDefault);
        $this->assertNull($instance->default);

        $container->bind(ContainerConcreteStub::class, fn (): ContainerConcreteStub => new ContainerConcreteStub);
        $instance = $container->make(ContainerClassWithDefaultValueStub::class);
        $this->assertInstanceOf(ContainerConcreteStub::class, $instance->default);
    }

    public function testResolutionOfClassWithDefaultParametersAndContextualBindings(): void
    {
        $container = new Container;

        $container->when(ContainerClassWithDefaultValueStub::class)
            ->needs(ContainerConcreteStub::class)
            ->give(fn () => new ContainerConcreteStub);
        $instance = $container->make(ContainerClassWithDefaultValueStub::class);
        $this->assertInstanceOf(ContainerConcreteStub::class, $instance->default);
    }

    public function testObjectDefaultsAreFreshAcrossCachedBuildRecipes(): void
    {
        $container = new Container;
        $override = new ContainerDefaultValue;
        $initial = ContainerDefaultValue::$created;

        $container->isScoped(ContainerObjectDefaultStub::class);
        $container->buildWith(ContainerObjectDefaultStub::class, ['value' => $override, 'nested' => []]);
        $this->assertSame($initial, ContainerDefaultValue::$created);

        $first = $container->build(ContainerObjectDefaultStub::class);
        $second = $container->build(ContainerObjectDefaultStub::class);

        $this->assertSame($initial + 4, ContainerDefaultValue::$created);
        $this->assertNotSame($first->value, $second->value);
        $this->assertNotSame($first->nested[0], $second->nested[0]);
    }

    public function testScalarAndEnumDefaultsDoNotRetainReflectionParameters(): void
    {
        Container::flushState();

        $container = new Container;
        $container->build(ContainerCachedDefaultStub::class);

        $buildRecipes = new ReflectionProperty(Container::class, 'buildRecipes');
        $recipe = $buildRecipes->getValue()[ContainerCachedDefaultStub::class];

        foreach ($recipe->parameters as $parameter) {
            $this->assertNull($parameter->reflectionParameter);
            $this->assertFalse($parameter->refreshDefault);
            $this->assertNull($parameter->unresolvableMessage);
        }
    }

    public function testConcreteVariadicDependencyIsPreservedAsOneArgument(): void
    {
        $container = new Container;

        $resolved = $container->make(ContainerVariadicDependencyConsumer::class);

        $this->assertCount(1, $resolved->dependencies);
        $this->assertInstanceOf(ContainerConcreteStub::class, $resolved->dependencies[0]);
    }

    public function testUnboundAbstractVariadicReportsTheMissingBindingBeforeItsConstructorScope(): void
    {
        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage('Target [' . ContainerPlugin::class . '] is not instantiable while building [' . ContainerPluginConsumer::class . ']');

        (new Container)->make(ContainerPluginConsumer::class);
    }

    public function testVariadicDependencyPropagatesABrokenBinding(): void
    {
        $container = new Container;
        $container->bind(ContainerConcreteStub::class, fn () => $container->make(IContainerContractStub::class));

        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage('Target [' . IContainerContractStub::class . '] is not instantiable');
        $container->make(ContainerVariadicDependencyConsumer::class);
    }

    public function testVariadicListPropagatesScopedDependencyFailures(): void
    {
        $container = new Container;
        $container->scoped('scoped.entry', ContainerConcreteStub::class);
        $container->when(ContainerVariadicDependencyConsumer::class)
            ->needs(ContainerConcreteStub::class)
            ->give(['scoped.entry']);

        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage('[scoped.entry]');
        $container->make(ContainerVariadicDependencyConsumer::class);
    }

    public function testVariadicResolutionPreservesWrappedCancellation(): void
    {
        $container = new Container;
        $failure = new BindingResolutionException('Cleanup failed', previous: new CanceledException);
        $container->bind(ContainerConcreteStub::class, static fn () => throw $failure);

        $this->expectExceptionObject($failure);
        $container->make(ContainerVariadicDependencyConsumer::class);
    }

    public function testContextualVariadicDependenciesRemainAnArray(): void
    {
        $container = new Container;
        $first = new ContainerConcreteStub;
        $second = new ContainerConcreteStub;
        $container->instance('first.variadic', $first);
        $container->instance('second.variadic', $second);

        $container->when(ContainerVariadicDependencyConsumer::class)
            ->needs(ContainerConcreteStub::class)
            ->give(['first.variadic', 'second.variadic']);

        $resolved = $container->make(ContainerVariadicDependencyConsumer::class);

        $this->assertSame([$first, $second], $resolved->dependencies);
    }

    public function testBound(): void
    {
        $container = new Container;
        $container->bind(ContainerConcreteStub::class, function () {
        });
        $this->assertTrue($container->bound(ContainerConcreteStub::class));
        $this->assertFalse($container->bound(IContainerContractStub::class));

        $container = new Container;
        $container->bind(IContainerContractStub::class, ContainerConcreteStub::class);
        $this->assertTrue($container->bound(IContainerContractStub::class));
        $this->assertFalse($container->bound(ContainerConcreteStub::class));
    }

    public function testBoundInstanceAndAliasCheck(): void
    {
        $container = new Container;
        $container->instance('object', new stdClass);
        $container->alias('object', 'alias');

        $this->assertTrue($container->bound('object'));
        $this->assertTrue($container->bound('alias'));
    }

    public function testGeneratedBindingsDoNotKeepTheirContainerAlive(): void
    {
        $container = new Container;
        $container->bind('service', stdClass::class);
        $container->refresh('service', new ArrayObject, 'append');
        $container->when(ContainerConcreteStub::class)->needs('$name')->giveConfig('app.name');
        $container->when(ContainerConcreteStub::class)->needs('$handlers')->giveTagged('handlers');

        $reference = WeakReference::create($container);
        unset($container);

        $this->assertNull($reference->get());
    }

    public function testReboundListeners(): void
    {
        unset($_SERVER['__test.rebind']);

        $container = new Container;
        $container->bind('foo', function () {
        });
        $container->rebinding('foo', function () {
            $_SERVER['__test.rebind'] = true;
        });
        $container->bind('foo', function () {
        });

        $this->assertTrue($_SERVER['__test.rebind']);
    }

    public function testReboundListenersOnInstances(): void
    {
        unset($_SERVER['__test.rebind']);

        $container = new Container;
        $container->instance('foo', function () {
        });
        $container->rebinding('foo', function () {
            $_SERVER['__test.rebind'] = true;
        });
        $container->instance('foo', function () {
        });

        $this->assertTrue($_SERVER['__test.rebind']);
    }

    public function testReboundListenersOnInstancesOnlyFiresIfWasAlreadyBound(): void
    {
        $_SERVER['__test.rebind'] = false;

        $container = new Container;
        $container->rebinding('foo', function () {
            $_SERVER['__test.rebind'] = true;
        });
        $container->instance('foo', function () {
        });

        $this->assertFalse($_SERVER['__test.rebind']);
    }

    public function testInternalClassWithDefaultParameters(): void
    {
        $this->expectExceptionObject(new BindingResolutionException('Unresolvable dependency resolving [$first] in class Hypervel\Tests\Container\ContainerTest\ContainerMixedPrimitiveStub'));

        $container = new Container;
        $container->make(ContainerMixedPrimitiveStub::class, []);
    }

    public function testUnresolvablePrimitiveErrorReferencesDeclaringClass(): void
    {
        // When class B extends A and A declares the constructor with an
        // unresolvable param, the error message should reference A (the
        // declaring class), not B (the class being built).
        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessageIsOrContains(
            'Unresolvable dependency resolving [$value] in class '
            . ContainerInheritedConstructorParentStub::class
        );

        $container = new Container;
        $container->make(ContainerInheritedConstructorChildStub::class);
    }

    public function testBindingResolutionExceptionMessage(): void
    {
        $this->expectExceptionObject(new BindingResolutionException('Target [Hypervel\Tests\Container\ContainerTest\IContainerContractStub] is not instantiable.'));

        $container = new Container;
        $container->make(IContainerContractStub::class, []);
    }

    public function testBindingResolutionExceptionMessageIncludesBuildStack(): void
    {
        $this->expectExceptionObject(new BindingResolutionException('Target [Hypervel\Tests\Container\ContainerTest\IContainerContractStub] is not instantiable while building [Hypervel\Tests\Container\ContainerTest\ContainerDependentStub].'));

        $container = new Container;
        $container->make(ContainerDependentStub::class, []);
    }

    public function testBindingResolutionExceptionMessageWhenClassDoesNotExist(): void
    {
        $this->expectExceptionObject(new BindingResolutionException('Target class [Foo\Bar\Baz\DummyClass] does not exist.'));

        $container = new Container;
        $container->build('Foo\Bar\Baz\DummyClass');
    }

    public function testForgetInstanceForgetsInstance(): void
    {
        $container = new Container;
        $containerConcreteStub = new ContainerConcreteStub;
        $container->instance(ContainerConcreteStub::class, $containerConcreteStub);
        $this->assertTrue($container->bound(ContainerConcreteStub::class));
        $this->assertTrue($container->isShared(ContainerConcreteStub::class));
        $container->forgetInstance(ContainerConcreteStub::class);
        $this->assertFalse($container->bound(ContainerConcreteStub::class));
        $this->assertFalse($container->isShared(ContainerConcreteStub::class));
    }

    public function testForgetInstanceResolvesAliasBeforeForgettingCachedInstance(): void
    {
        $container = new Container;
        $container->singleton(ContainerConcreteStub::class);
        $container->alias(ContainerConcreteStub::class, 'container.stub');

        $first = $container->make('container.stub');
        $container->forgetInstance('container.stub');
        $second = $container->make('container.stub');

        $this->assertNotSame($first, $second);
        $this->assertSame($second, $container->make(ContainerConcreteStub::class));
    }

    public function testForgetInstanceForgetsScopedInstance(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);

        $first = $container->make(ContainerConcreteStub::class);
        $container->forgetInstance(ContainerConcreteStub::class);
        $second = $container->make(ContainerConcreteStub::class);

        $this->assertNotSame($first, $second);
    }

    public function testForgettingTemporaryInstanceRestoresScopedLifecycle(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);
        $temporary = new ContainerConcreteStub;

        $container->instance(ContainerConcreteStub::class, $temporary);

        $this->assertSame($temporary, $container->make(ContainerConcreteStub::class));

        $container->forgetInstance(ContainerConcreteStub::class);

        $restored = $container->make(ContainerConcreteStub::class);

        $this->assertNotSame($temporary, $restored);
        $this->assertSame($restored, $container->make(ContainerConcreteStub::class));
    }

    public function testResolvedScopedReportsWhetherAScopedBindingWasResolved(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);

        $this->assertFalse($container->resolvedScoped(ContainerConcreteStub::class));

        $container->make(ContainerConcreteStub::class);

        $this->assertTrue($container->resolvedScoped(ContainerConcreteStub::class));
    }

    public function testResolvedScopedIsFalseForBindingsThatAreNotScoped(): void
    {
        $container = new Container;
        $container->singleton('singleton', fn (): stdClass => new stdClass);
        $container->bind('transient', fn (): stdClass => new stdClass);

        $container->make('singleton');
        $container->make('transient');

        $this->assertFalse($container->resolvedScoped('singleton'));
        $this->assertFalse($container->resolvedScoped('transient'));
        $this->assertFalse($container->resolvedScoped('unbound'));
    }

    public function testResolvedScopedResolvesAliases(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);
        $container->alias(ContainerConcreteStub::class, 'stub');

        $this->assertFalse($container->resolvedScoped('stub'));

        $container->make(ContainerConcreteStub::class);

        $this->assertTrue($container->resolvedScoped('stub'));
    }

    public function testResolvedScopedSeesAnInstanceReplacingAScopedBinding(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);

        // instance() supersedes the scoped binding during resolution, so an
        // existing instance counts as resolved for the current coroutine.
        $container->instance(ContainerConcreteStub::class, new ContainerConcreteStub);

        $this->assertTrue($container->resolvedScoped(ContainerConcreteStub::class));
    }

    public function testResolvedScopedIsIsolatedBetweenCoroutines(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);

        [$resolver, $observer] = parallel([
            function () use ($container) {
                $container->make(ContainerConcreteStub::class);
                usleep(5000);

                return $container->resolvedScoped(ContainerConcreteStub::class);
            },
            function () use ($container) {
                usleep(1000);

                return $container->resolvedScoped(ContainerConcreteStub::class);
            },
        ]);

        $this->assertTrue($resolver);
        $this->assertFalse($observer, 'A scoped instance resolved in one coroutine leaked into another.');
    }

    public function testScopedInstancesAreIsolatedBetweenContainers(): void
    {
        $first = new Container;
        $second = new Container;
        $first->scoped(ContainerConcreteStub::class);
        $second->scoped(ContainerConcreteStub::class);

        $instance = $first->make(ContainerConcreteStub::class);

        $this->assertFalse($second->resolvedScoped(ContainerConcreteStub::class));
        $this->assertFalse($second->isScopedInstance($instance));
        $this->assertNotSame($instance, $second->make(ContainerConcreteStub::class));
    }

    public function testResolvedSharedReportsWorkerSharedInstances(): void
    {
        $container = new Container;
        $container->singleton('singleton', fn (): stdClass => new stdClass);
        $container->alias(ContainerConcreteStub::class, 'stub');

        $this->assertFalse($container->resolvedShared('singleton'));
        $this->assertFalse($container->resolvedShared(ContainerConcreteStub::class));

        $container->make('singleton');
        $container->make(ContainerConcreteStub::class);

        $this->assertTrue($container->resolvedShared('singleton'));
        $this->assertTrue($container->resolvedShared(ContainerConcreteStub::class));
        $this->assertTrue($container->resolvedShared('stub'));
    }

    public function testResolvedSharedIsFalseForResolutionsTheWorkerDoesNotKeep(): void
    {
        $container = new Container;
        $container->bind('transient', fn (): stdClass => new stdClass);
        $container->scoped('scoped', fn (): stdClass => new stdClass);
        $container->singleton('shared', fn (): stdClass => new stdClass);
        $container->bind('selector', fn (Container $container): stdClass => $container->make('shared'));

        $container->make('transient');
        $container->make('scoped');
        $container->make(TransientStub::class);
        $container->make('selector');

        $this->assertFalse($container->resolvedShared('transient'));
        $this->assertFalse($container->resolvedShared('scoped'));
        $this->assertFalse($container->resolvedShared(TransientStub::class));
        $this->assertFalse($container->resolvedShared('selector'));
        $this->assertTrue($container->resolvedShared('shared'));
    }

    public function testResolvedSharedSeesAnInstanceReplacingAScopedBinding(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);
        $container->instance(ContainerConcreteStub::class, new ContainerConcreteStub);

        $this->assertTrue($container->resolvedShared(ContainerConcreteStub::class));
    }

    /**
     * @param Closure(Container): void $invalidate
     */
    #[DataProvider('scopedInstanceInvalidationProvider')]
    public function testInvalidatingScopedInstancesLeavesOtherContainersIntact(Closure $invalidate): void
    {
        $first = new Container;
        $second = new Container;
        $first->scoped(ContainerConcreteStub::class);
        $second->scoped(ContainerConcreteStub::class);

        $instance = $first->make(ContainerConcreteStub::class);
        $second->make(ContainerConcreteStub::class);

        $invalidate($second);

        $this->assertSame($instance, $first->make(ContainerConcreteStub::class));
    }

    public static function scopedInstanceInvalidationProvider(): array
    {
        return [
            'forgetInstance' => [static fn (Container $container) => $container->forgetInstance(ContainerConcreteStub::class)],
            'forgetInstances' => [static fn (Container $container) => $container->forgetInstances()],
            'forgetScopedInstances' => [static fn (Container $container) => $container->forgetScopedInstances()],
            'bind' => [static fn (Container $container) => $container->bind(ContainerConcreteStub::class)],
            'instance' => [static fn (Container $container) => $container->instance(ContainerConcreteStub::class, new ContainerConcreteStub)],
            'extend' => [static fn (Container $container) => $container->extend(ContainerConcreteStub::class, static fn (): ContainerConcreteStub => new ContainerConcreteStub)],
        ];
    }

    public function testResolvingThroughAnotherContainerIsNotCircular(): void
    {
        $inner = new Container;
        $outer = new Container;
        $outer->bind(ContainerConcreteStub::class, static fn (): ContainerConcreteStub => $inner->make(ContainerConcreteStub::class));

        $this->assertInstanceOf(ContainerConcreteStub::class, $outer->make(ContainerConcreteStub::class));
    }

    public function testClonedContainerStartsWithTheCurrentScopedInstances(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);
        $instance = $container->make(ContainerConcreteStub::class);

        $clone = clone $container;

        $this->assertTrue($clone->isScopedInstance($instance));
        $this->assertSame($instance, $clone->make(ContainerConcreteStub::class));
    }

    public function testInvalidatingAClonedContainersScopedInstancesLeavesTheOriginalIntact(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);
        $instance = $container->make(ContainerConcreteStub::class);

        $clone = clone $container;
        $clone->forgetScopedInstances();

        $this->assertNotSame($instance, $clone->make(ContainerConcreteStub::class));
        $this->assertSame($instance, $container->make(ContainerConcreteStub::class));
    }

    public function testContainerClonedBeforeResolvingScopedInstancesResolvesItsOwn(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);

        $clone = clone $container;

        $this->assertNotSame($container->make(ContainerConcreteStub::class), $clone->make(ContainerConcreteStub::class));
    }

    public function testExplicitTransientBindingOverridesScopedAttribute(): void
    {
        $container = new Container;
        $container->bind(ContainerScopedAttribute::class);

        $first = $container->make(ContainerScopedAttribute::class);
        $second = $container->make(ContainerScopedAttribute::class);

        $this->assertFalse($container->isScoped(ContainerScopedAttribute::class));
        $this->assertFalse($container->isShared(ContainerScopedAttribute::class));
        $this->assertNotSame($first, $second);
    }

    public function testExplicitSingletonBindingOverridesScopedAttribute(): void
    {
        $container = new Container;
        $container->singleton(ContainerScopedAttribute::class);

        $first = $container->make(ContainerScopedAttribute::class);

        $container->forgetScopedInstances();

        $this->assertFalse($container->isScoped(ContainerScopedAttribute::class));
        $this->assertSame($first, $container->make(ContainerScopedAttribute::class));
    }

    public function testForgetInstancesForgetsAllInstances(): void
    {
        $container = new Container;
        $containerConcreteStub1 = new ContainerConcreteStub;
        $containerConcreteStub2 = new ContainerConcreteStub;
        $containerConcreteStub3 = new ContainerConcreteStub;
        $container->instance('Instance1', $containerConcreteStub1);
        $container->instance('Instance2', $containerConcreteStub2);
        $container->instance('Instance3', $containerConcreteStub3);
        $this->assertTrue($container->isShared('Instance1'));
        $this->assertTrue($container->isShared('Instance2'));
        $this->assertTrue($container->isShared('Instance3'));
        $container->forgetInstances();
        $this->assertFalse($container->isShared('Instance1'));
        $this->assertFalse($container->isShared('Instance2'));
        $this->assertFalse($container->isShared('Instance3'));
    }

    public function testForgetInstancesClearsScopedInstances(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);

        $first = $container->make(ContainerConcreteStub::class);
        $container->forgetInstances();
        $second = $container->make(ContainerConcreteStub::class);

        $this->assertNotSame($first, $second);
    }

    public function testContainerFlushFlushesAllBindingsAliasesAndResolvedInstances(): void
    {
        $container = new Container;
        $container->bind('ConcreteStub', function () {
            return new ContainerConcreteStub;
        }, true);
        $container->alias('ConcreteStub', 'ContainerConcreteStub');
        $container->make('ConcreteStub');
        $this->assertTrue($container->resolved('ConcreteStub'));
        $this->assertTrue($container->isAlias('ContainerConcreteStub'));
        $this->assertArrayHasKey('ConcreteStub', $container->getBindings());
        $this->assertTrue($container->isShared('ConcreteStub'));
        $container->flush();
        $this->assertFalse($container->resolved('ConcreteStub'));
        $this->assertFalse($container->isAlias('ContainerConcreteStub'));
        $this->assertEmpty($container->getBindings());
        $this->assertFalse($container->isShared('ConcreteStub'));
    }

    public function testFlushStateClearsBuildRecipeCache(): void
    {
        Container::flushState();

        $container = new Container;
        $container->build(ContainerFlushStateBuildRecipeStub::class);

        $buildRecipes = new ReflectionProperty(Container::class, 'buildRecipes');

        $this->assertArrayHasKey(ContainerFlushStateBuildRecipeStub::class, $buildRecipes->getValue());

        Container::flushState();

        $this->assertSame([], $buildRecipes->getValue());
    }

    public function testFlushClearsScopedInstances(): void
    {
        $container = new Container;
        $container->scoped(ContainerConcreteStub::class);

        $first = $container->make(ContainerConcreteStub::class);

        $container->flush();

        // Re-register after flush (flush clears all bindings)
        $container->scoped(ContainerConcreteStub::class);
        $second = $container->make(ContainerConcreteStub::class);

        $this->assertNotSame($first, $second);
    }

    public function testRebindingScopedBindingClearsStaleContextInstance(): void
    {
        $container = new Container;
        $container->scoped(IContainerContractStub::class, ContainerImplementationStub::class);

        $first = $container->make(IContainerContractStub::class);
        $this->assertInstanceOf(ContainerImplementationStub::class, $first);

        // Rebind to a different concrete — dropStaleInstances should clear the scoped Context entry
        $container->bind(IContainerContractStub::class, ContainerImplementationStubTwo::class);

        $second = $container->make(IContainerContractStub::class);
        $this->assertInstanceOf(ContainerImplementationStubTwo::class, $second);
    }

    public function testExtendingResolvedAutoSingletonUpdatesCachedInstance(): void
    {
        $container = new Container;
        $original = $container->make(AutoSingletonStub::class);
        $replacement = new AutoSingletonStub;

        $container->extend(AutoSingletonStub::class, fn ($instance) => $replacement);

        $this->assertNotSame($original, $replacement);
        $this->assertSame($replacement, $container->make(AutoSingletonStub::class));
    }

    public function testResolvedResolvesAliasToBindingNameBeforeChecking(): void
    {
        $container = new Container;
        $container->bind('ConcreteStub', function () {
            return new ContainerConcreteStub;
        }, true);
        $container->alias('ConcreteStub', 'foo');

        $this->assertFalse($container->resolved('ConcreteStub'));
        $this->assertFalse($container->resolved('foo'));

        $container->make('ConcreteStub');

        $this->assertTrue($container->resolved('ConcreteStub'));
        $this->assertTrue($container->resolved('foo'));
    }

    public function testGetAlias(): void
    {
        $container = new Container;
        $container->alias('ConcreteStub', 'foo');
        $this->assertSame('ConcreteStub', $container->getAlias('foo'));
    }

    public function testCurrentlyResolving(): void
    {
        $container = new Container;

        $container->afterResolvingAttribute(ContainerCurrentResolvingAttribute::class, function ($attr, $instance, $container) {
            $this->assertEquals(ContainerCurrentResolvingConcrete::class, $container->currentlyResolving());
        });

        $container->when(ContainerCurrentResolvingConcrete::class)
            ->needs('$currentlyResolving')
            ->give(fn ($container) => $container->currentlyResolving());

        $resolved = $container->make(ContainerCurrentResolvingConcrete::class);

        $this->assertEquals(ContainerCurrentResolvingConcrete::class, $resolved->currentlyResolving);
    }

    public function testCurrentlyResolvingClosureReturnsItsObjectId(): void
    {
        $container = new Container;
        $currentlyResolving = null;
        $factory = function (Container $container) use (&$currentlyResolving): stdClass {
            $currentlyResolving = $container->currentlyResolving();

            return new stdClass;
        };

        $container->build($factory);

        $this->assertSame(spl_object_id($factory), $currentlyResolving);
        $this->assertNull($container->currentlyResolving());
    }

    public function testContextualNullTakesPrecedenceOverPrimitiveBindingAndDefault(): void
    {
        $container = new Container;
        $container->when(ContainerContextualNullFallbacks::class)
            ->needs('$bound')
            ->give('bound value');

        $resolved = $container->make(ContainerContextualNullFallbacks::class);

        $this->assertNull($resolved->bound);
        $this->assertNull($resolved->default);
    }

    public function testCurrentlyResolvingDoesNotCreateResolutionStateWhenIdle(): void
    {
        $container = new ContainerStateInspectionStub;

        $this->assertFalse($container->hasResolutionState());
        $this->assertNull($container->currentlyResolving());
        $this->assertFalse($container->hasResolutionState());
    }

    public function testCachedSingletonDoesNotCreateResolutionStateWhenContextualBindingsExist(): void
    {
        $container = new ContainerStateInspectionStub;
        $instance = new stdClass;

        $container->when(ContainerCurrentResolvingConcrete::class)
            ->needs('$currentlyResolving')
            ->give('resolved');
        $container->instance('cached', $instance);

        $this->assertFalse($container->hasResolutionState());
        $this->assertSame($instance, $container->make('cached'));
        $this->assertFalse($container->hasResolutionState());
    }

    public function testGetAliasRecursive(): void
    {
        $container = new Container;
        $container->alias('ConcreteStub', 'foo');
        $container->alias('foo', 'bar');
        $container->alias('bar', 'baz');
        $this->assertSame('ConcreteStub', $container->getAlias('baz'));
        $this->assertTrue($container->isAlias('baz'));
        $this->assertTrue($container->isAlias('bar'));
        $this->assertTrue($container->isAlias('foo'));
    }

    public function testRepointingAliasCycleIsRejectedBeforeMutation(): void
    {
        $container = new Container;
        $container->alias('service', 'first');
        $container->alias('first', 'second');

        try {
            $container->alias('second', 'first');
            $this->fail('Expected the alias cycle to be rejected.');
        } catch (LogicException $exception) {
            $this->assertSame('Alias [first] would create a circular alias chain.', $exception->getMessage());
        }

        $this->assertSame('service', $container->getAlias('first'));
        $this->assertSame('service', $container->getAlias('second'));
    }

    public function testItThrowsExceptionWhenAbstractIsSameAsAlias(): void
    {
        $this->expectExceptionObject(new LogicException('[name] is aliased to itself.'));

        $container = new Container;
        $container->alias('name', 'name');
    }

    public function testItThrowsExceptionOnCircularAliasReference(): void
    {
        $this->expectExceptionObject(new LogicException('Alias [a] would create a circular alias chain.'));

        $container = new Container;
        $container->alias('a', 'b');
        $container->alias('b', 'a');
    }

    public function testItThrowsExceptionOnIndirectCircularAliasReference(): void
    {
        $this->expectExceptionObject(new LogicException('Alias [a] would create a circular alias chain.'));

        $container = new Container;
        $container->alias('a', 'b');
        $container->alias('b', 'c');
        $container->alias('c', 'a');
    }

    public function testContainerGetFactory(): void
    {
        $container = new Container;
        $container->bind('name', function () {
            return 'Taylor';
        });

        $factory = $container->factory('name');
        $this->assertEquals($container->make('name'), $factory());
    }

    public function testMakeWithMethodIsAnAliasForMakeMethod(): void
    {
        $mock = $this->getMockBuilder(Container::class)
            ->onlyMethods(['make'])
            ->getMock();

        $mock->expects($this->once())
            ->method('make')
            ->with(ContainerDefaultValueStub::class, ['default' => 'laurence'])
            ->willReturn(new stdClass);

        $result = $mock->makeWith(ContainerDefaultValueStub::class, ['default' => 'laurence']);

        $this->assertInstanceOf(stdClass::class, $result);
    }

    public function testResolvingWithArrayOfParameters(): void
    {
        $container = new Container;
        $instance = $container->make(ContainerDefaultValueStub::class, ['default' => 'adam']);
        $this->assertSame('adam', $instance->default);

        $instance = $container->make(ContainerDefaultValueStub::class);
        $this->assertSame('taylor', $instance->default);

        $container->bind('foo', function ($app, $config) {
            return $config;
        });

        $this->assertEquals([1, 2, 3], $container->make('foo', [1, 2, 3]));
    }

    public function testResolvingWithArrayOfMixedParameters(): void
    {
        $container = new Container;
        $instance = $container->make(ContainerMixedPrimitiveStub::class, ['first' => 1, 'last' => 2, 'third' => 3]);
        $this->assertSame(1, $instance->first);
        $this->assertInstanceOf(ContainerConcreteStub::class, $instance->stub);
        $this->assertSame(2, $instance->last);
        $this->assertFalse(isset($instance->third));
    }

    public function testResolvingWithUsingAnInterface(): void
    {
        $container = new Container;
        $container->bind(IContainerContractStub::class, ContainerInjectVariableStubWithInterfaceImplementation::class);
        $instance = $container->make(IContainerContractStub::class, ['something' => 'laurence']);
        $this->assertSame('laurence', $instance->something);
    }

    public function testNestedParameterOverride(): void
    {
        $container = new Container;
        $container->bind('foo', function ($app, $config) {
            return $app->make('bar', ['name' => 'Taylor']);
        });
        $container->bind('bar', function ($app, $config) {
            return $config;
        });

        $this->assertEquals(['name' => 'Taylor'], $container->make('foo', ['something']));
    }

    public function testNestedParametersAreResetForFreshMake(): void
    {
        $container = new Container;

        $container->bind('foo', function ($app, $config) {
            return $app->make('bar');
        });

        $container->bind('bar', function ($app, $config) {
            return $config;
        });

        $this->assertSame([], $container->make('foo', ['something']));
    }

    public function testSingletonBindingsNotRespectedWithMakeParameters(): void
    {
        $container = new Container;

        $container->singleton('foo', function ($app, $config) {
            return $config;
        });

        $this->assertEquals(['name' => 'taylor'], $container->make('foo', ['name' => 'taylor']));
        $this->assertEquals(['name' => 'abigail'], $container->make('foo', ['name' => 'abigail']));
    }

    public function testCanBuildWithoutParameterStackWithNoConstructors(): void
    {
        $container = new Container;
        $this->assertInstanceOf(ContainerConcreteStub::class, $container->build(ContainerConcreteStub::class));
    }

    public function testCanBuildWithoutParameterStackWithConstructors(): void
    {
        $container = new Container;
        $container->bind(IContainerContractStub::class, ContainerImplementationStub::class);
        $this->assertInstanceOf(ContainerDependentStub::class, $container->build(ContainerDependentStub::class));
    }

    public function testBuildWithReturnsFreshInstancePerCall(): void
    {
        $container = new Container;

        $first = $container->buildWith(ContainerDefaultValueStub::class);
        $second = $container->buildWith(ContainerDefaultValueStub::class);

        $this->assertNotSame($first, $second);
        $this->assertSame('taylor', $first->default);
        $this->assertSame('taylor', $second->default);
    }

    public function testBuildWithAppliesParameterOverrides(): void
    {
        $container = new Container;

        $instance = $container->buildWith(ContainerDefaultValueStub::class, ['default' => 'abigail']);

        $this->assertSame('abigail', $instance->default);
        $this->assertInstanceOf(ContainerConcreteStub::class, $instance->stub);
    }

    public function testBuildWithBypassesAutoSingletonCache(): void
    {
        $container = new Container;

        $autoSingletons = fn () => (fn () => $this->autoSingletons)->call($container);

        $first = $container->buildWith(ContainerDefaultValueStub::class);

        $this->assertArrayNotHasKey(ContainerDefaultValueStub::class, $autoSingletons());

        $cached = $container->make(ContainerDefaultValueStub::class);

        $this->assertNotSame($first, $cached);
        $this->assertSame($cached, $container->make(ContainerDefaultValueStub::class));

        $third = $container->buildWith(ContainerDefaultValueStub::class);

        $this->assertNotSame($cached, $third);
    }

    public function testBuildWithSupportsClosureConcrete(): void
    {
        $container = new Container;

        $result = $container->buildWith(fn ($app, $config) => $config);

        $this->assertSame([], $result);

        $resultWithParams = $container->buildWith(fn ($app, $config) => $config, ['name' => 'taylor']);

        $this->assertSame(['name' => 'taylor'], $resultWithParams);
    }

    public function testContainerKnowsEntry(): void
    {
        $container = new Container;
        $container->bind(IContainerContractStub::class, ContainerImplementationStub::class);
        $this->assertTrue($container->has(IContainerContractStub::class));
    }

    public function testContainerCanBindAnyWord(): void
    {
        $container = new Container;
        $container->bind('Taylor', stdClass::class);
        $this->assertInstanceOf(stdClass::class, $container->get('Taylor'));
    }

    public function testUnknownEntryThrowsException(): void
    {
        $this->expectException(EntryNotFoundException::class);

        $container = new Container;

        try {
            $container->get('Taylor');
        } finally {
            $this->assertArrayNotHasKey('Taylor', (new ReflectionProperty($container, 'buildRecipes'))->getValue());
            $this->assertArrayNotHasKey('Taylor', (new ReflectionProperty($container, 'checkedForAttributeBindings'))->getValue($container));
        }
    }

    public function testCustomBuildCanResolveAnUnknownClassName(): void
    {
        $container = new class extends Container {
            /**
             * Resolve a service by its virtual name.
             */
            public function build(Closure|string $concrete): mixed
            {
                return $concrete === 'virtual' ? new stdClass : parent::build($concrete);
            }
        };

        $this->assertInstanceOf(stdClass::class, $container->make('virtual'));
    }

    public function testGetPreservesCancellationWhileResolvingUnboundConcrete(): void
    {
        $cancellation = new CanceledException('canceled');
        $container = new Container;
        $container->beforeResolving(ContainerConcreteStub::class, fn () => throw $cancellation);

        try {
            $container->get(ContainerConcreteStub::class);

            $this->fail('The cancellation was not preserved.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testBoundEntriesThrowsContainerExceptionWhenNotResolvable(): void
    {
        $this->expectException(ContainerExceptionInterface::class);

        $container = new Container;
        $container->bind('Taylor', IContainerContractStub::class);

        $container->get('Taylor');
    }

    public function testContainerCanResolveClasses(): void
    {
        $container = new Container;
        $class = $container->get(ContainerConcreteStub::class);

        $this->assertInstanceOf(ContainerConcreteStub::class, $class);
    }

    public function testMethodLevelContextualBinding(): void
    {
        $container = new Container;

        $container->bind(IContainerContractStub::class, ContainerImplementationStubTwo::class);

        $container->when(ContainerContextualBindingCallTarget::class)
            ->needs(IContainerContractStub::class)
            ->give(ContainerImplementationStub::class);

        $result = $container->call([new ContainerContextualBindingCallTarget, 'work']);

        $this->assertInstanceOf(ContainerImplementationStub::class, $result);
    }

    public function testContainerSingletonAttribute(): void
    {
        $container = new Container;
        $firstInstantiation = $container->get(ContainerSingletonAttribute::class);

        $secondInstantiation = $container->get(ContainerSingletonAttribute::class);

        $this->assertSame($firstInstantiation, $secondInstantiation);
    }

    public function testContainerScopedAttribute(): void
    {
        $container = new Container;
        $firstInstantiation = $container->get(ContainerScopedAttribute::class);
        $secondInstantiation = $container->get(ContainerScopedAttribute::class);

        $this->assertSame($firstInstantiation, $secondInstantiation);

        $container->forgetScopedInstances();

        $thirdInstantiation = $container->get(ContainerScopedAttribute::class);
        $this->assertNotSame($firstInstantiation, $thirdInstantiation);
    }

    public function testBindInterfaceToSingleton(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn ($arr) => true);
        $firstInstantiation = $container->get(ContainerBindSingletonTestInterface::class);
        $secondInstantiation = $container->get(ContainerBindSingletonTestInterface::class);

        $this->assertSame($firstInstantiation, $secondInstantiation);
    }

    public function testBindInterfaceToScoped(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn ($arr) => $arr === ['test']);
        $firstInstantiation = $container->get(ContainerBindScopedTestInterface::class);
        $secondInstantiation = $container->get(ContainerBindScopedTestInterface::class);

        $this->assertSame($firstInstantiation, $secondInstantiation);

        // With a different environment
        $container->resolveEnvironmentUsing(fn ($arr) => $arr === ['test2']);
        $thirdInstantiation = $container->get(ContainerBindScopedTestInterface::class);
        $this->assertSame($firstInstantiation, $thirdInstantiation);

        $container->forgetScopedInstances();

        $thirdInstantiation = $container->get(ContainerBindScopedTestInterface::class);
        $this->assertNotSame($firstInstantiation, $thirdInstantiation);
    }

    public function testWildcardBindingButNoEnvironmentResolveSetThrowsBindingResolutionException(): void
    {
        $this->expectException(BindingResolutionException::class);
        $container = new Container;

        $container->make(WildcardOnlyInterface::class);
    }

    public function testBindAttributeIsRecheckedAfterEnvironmentResolverIsSet(): void
    {
        $container = new Container;

        try {
            $container->make(WildcardOnlyInterface::class);

            $this->fail('Expected binding resolution to fail without an environment resolver.');
        } catch (BindingResolutionException) {
            // Continue after the expected first resolution failure.
        }

        $container->resolveEnvironmentUsing(fn (): bool => true);

        $this->assertInstanceOf(WildcardConcrete::class, $container->make(WildcardOnlyInterface::class));
    }

    public function testFailedAttributeResolutionCanBeRetried(): void
    {
        $container = new Container;
        $failure = new LogicException('Environment unavailable');
        $container->resolveEnvironmentUsing(static fn () => throw $failure);

        try {
            $container->make(MultiEnvInterface::class);
            $this->fail('Expected the environment check to fail.');
        } catch (LogicException $exception) {
            $this->assertSame($failure, $exception);
        }

        $container->resolveEnvironmentUsing(static fn (array $environments): bool => in_array('prod', $environments, true));
        $this->assertInstanceOf(ProdConcrete::class, $container->make(MultiEnvInterface::class));
    }

    public function testChecksForMoreSpecificEnvironmentBeforeFallingBackToDefault(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn ($env) => in_array('prod', $env));

        $instance = $container->make(WildcardAndProdInterface::class);

        $this->assertInstanceOf(ProdConcrete::class, $instance);
        $container->flush();
        $container->resolveEnvironmentUsing(fn ($env) => in_array('some_string', $env));
        $instance = $container->make(WildcardAndProdInterface::class);
        $this->assertInstanceOf(FallbackConcrete::class, $instance);
    }

    public function testCanPassAStringForEnvironmentEnvironment(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn ($env) => in_array('cli', $env));

        $instance = $container->make(CliOnlyInterface::class);

        $this->assertInstanceOf(CliConcrete::class, $instance);
    }

    public function testAnEmptyEnvironmentListThrowsAnException(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $container = new Container;
        $container->resolveEnvironmentUsing(fn () => true);
        $container->make(EmptyEnvInterface::class);
    }

    public function testContainerBindingsTakePrecedence(): void
    {
        $container = new Container;
        $container->bind(OverrideInterface::class, AltConcrete::class);

        $instance = $container->make(OverrideInterface::class);

        $this->assertInstanceOf(AltConcrete::class, $instance);
    }

    public function testFlushResetsEnvironmentResolverAndCheckedBindings(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn ($environments) => in_array('prod', $environments));

        $first = $container->make(MultiEnvInterface::class);
        $this->assertInstanceOf(ProdConcrete::class, $first);

        $container->flush();
        $container->resolveEnvironmentUsing(fn (array $environments) => in_array('dev', $environments));

        $second = $container->make(MultiEnvInterface::class);
        $this->assertInstanceOf(DevConcrete::class, $second);
    }

    public function testBindWhenBindsFirstConditionThatPasses(): void
    {
        $container = new Container;

        $this->assertInstanceOf(BindWhenTrueConcrete::class, $container->make(BindWhenInterface::class));
    }

    public function testBindWhenSingletonAttribute(): void
    {
        $container = new Container;

        $first = $container->make(BindWhenSingletonInterface::class);
        $second = $container->make(BindWhenSingletonInterface::class);

        $this->assertInstanceOf(BindWhenSingletonConcrete::class, $first);
        $this->assertSame($first, $second);
    }

    public function testBindWhenScopedAttribute(): void
    {
        $container = new Container;

        $first = $container->make(BindWhenScopedInterface::class);

        $this->assertSame($first, $container->make(BindWhenScopedInterface::class));

        $container->forgetScopedInstances();

        $this->assertNotSame($first, $container->make(BindWhenScopedInterface::class));
    }

    public function testBindWhenThrowsWhenNoConditionPasses(): void
    {
        $this->expectException(BindingResolutionException::class);

        (new Container)->make(BindWhenNoMatchInterface::class);
    }

    public function testBindWhenIsReevaluatedAfterAnInitialMiss(): void
    {
        $container = new Container;

        try {
            $container->make(BindWhenConditionalInterface::class);

            $this->fail('Expected binding resolution to fail when the BindWhen condition does not match.');
        } catch (BindingResolutionException) {
            // Continue after the expected first resolution failure.
        }

        $container->instance(BindWhenCondition::class, new BindWhenCondition);

        $this->assertInstanceOf(
            BindWhenConditionalConcrete::class,
            $container->make(BindWhenConditionalInterface::class),
        );
    }

    public function testBindWhenTakesPrecedenceOverBind(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn (): bool => true);

        $this->assertInstanceOf(
            BindWhenWinsConcrete::class,
            $container->make(BindWhenAndBindInterface::class),
        );
    }

    public function testBindWhenFallsThroughToBind(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn (): bool => true);

        $this->assertInstanceOf(
            BindFallbackConcrete::class,
            $container->make(BindWhenFallbackInterface::class),
        );
    }

    public function testBindAndBindWhenResolveInDeclarationOrder(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn (array $environments): bool => in_array('foobar', $environments, true));

        $this->assertInstanceOf(
            BindBeforeConcrete::class,
            $container->make(BindBeforeBindWhenInterface::class),
        );
    }

    public function testFirstWildcardBindWinsDuringAttributeResolution(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn (): bool => false);

        $this->assertInstanceOf(
            FirstWildcardConcrete::class,
            $container->make(MultipleWildcardBindInterface::class),
        );
    }

    public function testMatchingBindWhenConditionMaterializesWorkerLifetimeBinding(): void
    {
        $container = new Container;
        $state = new BindWhenState(true);
        $container->instance(BindWhenState::class, $state);

        $this->assertInstanceOf(
            BindWhenMaterializedConcrete::class,
            $container->make(BindWhenMaterializedInterface::class),
        );

        $state->enabled = false;

        $this->assertInstanceOf(
            BindWhenMaterializedConcrete::class,
            $container->make(BindWhenMaterializedInterface::class),
        );
    }

    public function testNoMatchingEnvironmentAndNoWildcardThrowsBindingResolutionException(): void
    {
        $this->expectException(BindingResolutionException::class);

        $container = new Container;
        $container->resolveEnvironmentUsing(fn () => false);

        $container->make(ProdEnvOnlyInterface::class);
    }

    public function testScopedSingletonWithBind(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn ($environments) => true);

        $original = $container->make(IsScoped::class);
        $new = $container->make(IsScoped::class);

        $this->assertSame($original, $new);
        $container->forgetScopedInstances();
        $this->assertNotSame($original, $container->make(IsScoped::class));
    }

    public function testIsScopedDetectsAttributeWithoutCallingIsShared(): void
    {
        $container = new Container;

        $this->assertTrue($container->isScoped(ContainerScopedAttribute::class));

        $container->alias(ContainerScopedAttribute::class, 'scoped.alias');
        $this->assertTrue($container->isScoped('scoped.alias'));
    }

    public function testExecutionScopedConstructorAttributeUsesTheExistingScopedLifetime(): void
    {
        ContainerExecutionScopeAttribute::$classifications = 0;
        $container = new Container;

        $this->assertTrue($container->isShared(ContainerExecutionScopedConsumer::class));
        $this->assertTrue($container->isScoped(ContainerExecutionScopedConsumer::class));

        $first = $container->make(ContainerExecutionScopedConsumer::class);
        $second = $container->make(ContainerExecutionScopedConsumer::class);

        $this->assertSame($first, $second);
        $this->assertArrayNotHasKey(
            ContainerExecutionScopedConsumer::class,
            (new ReflectionProperty($container, 'instances'))->getValue($container),
        );
        $this->assertArrayNotHasKey(
            ContainerExecutionScopedConsumer::class,
            (new ReflectionProperty($container, 'autoSingletons'))->getValue($container),
        );
        $this->assertSame(1, ContainerExecutionScopeAttribute::$classifications);

        $container->forgetScopedInstances();

        $this->assertNotSame($first, $container->make(ContainerExecutionScopedConsumer::class));
    }

    public function testStaticConstructorAttributeRetainsTheOrdinaryAutoSingletonLifetime(): void
    {
        ContainerExecutionScopeAttribute::$classifications = 0;
        $container = new Container;

        $this->assertFalse($container->isShared(ContainerStaticContextualConsumer::class));
        $this->assertFalse($container->isScoped(ContainerStaticContextualConsumer::class));
        $this->assertSame(
            $container->make(ContainerStaticContextualConsumer::class),
            $container->make(ContainerStaticContextualConsumer::class),
        );
        $this->assertSame(1, ContainerExecutionScopeAttribute::$classifications);
    }

    public function testExplicitLifetimesTakePrecedenceOverDerivedExecutionScope(): void
    {
        $transientContainer = new Container;
        $transientContainer->bind(ContainerExecutionScopedConsumer::class);

        $this->assertFalse($transientContainer->isShared(ContainerExecutionScopedConsumer::class));
        $this->assertFalse($transientContainer->isScoped(ContainerExecutionScopedConsumer::class));
        $this->assertNotSame(
            $transientContainer->make(ContainerExecutionScopedConsumer::class),
            $transientContainer->make(ContainerExecutionScopedConsumer::class),
        );

        $instanceContainer = new Container;
        $instance = new ContainerExecutionScopedConsumer(new stdClass);
        $instanceContainer->instance(ContainerExecutionScopedConsumer::class, $instance);

        $this->assertSame($instance, $instanceContainer->make(ContainerExecutionScopedConsumer::class));
        $this->assertTrue($instanceContainer->resolvedScoped(ContainerExecutionScopedConsumer::class));
    }

    #[DataProvider('workerSharedConsumersOfScopedDependencies')]
    public function testWorkerSharedLifetimesRejectScopedConstructorDependencies(
        Closure $register,
        string $abstract,
        string $concrete,
        string $parameter,
    ): void {
        $container = new Container;
        $register($container);

        try {
            $container->make($abstract);

            $this->fail('A worker-shared class resolved with a scoped constructor dependency.');
        } catch (BindingResolutionException $exception) {
            $this->assertSame(
                "[{$concrete}] is shared for the lifetime of the worker, but its constructor parameter [\${$parameter}] is scoped to one request or job. "
                . "Mark [{$concrete}] with #[Scoped], register it with scoped(), or resolve the dependency when it is used.",
                $exception->getMessage(),
            );
        }

        $this->assertFalse($container->resolvedShared($abstract));
    }

    /**
     * Provide worker-shared registrations whose class takes a scoped constructor dependency.
     */
    public static function workerSharedConsumersOfScopedDependencies(): array
    {
        return [
            'auto-singleton of a scoped class' => [
                static fn (Container $container) => null,
                ContainerScopedDependencyConsumer::class,
                ContainerScopedDependencyConsumer::class,
                'dependency',
            ],
            'auto-singleton of a scoped binding' => [
                static fn (Container $container) => $container->scoped(
                    ContainerImplicitLifetimeContract::class,
                    ContainerOrdinaryImplicitLifetimeConsumer::class,
                ),
                ContainerScopedContractConsumer::class,
                ContainerScopedContractConsumer::class,
                'dependency',
            ],
            'auto-singleton of a contract bound to a scoped class' => [
                static fn (Container $container) => $container->bind(
                    ContainerImplicitLifetimeContract::class,
                    ContainerScopedImplicitLifetimeConsumer::class,
                ),
                ContainerScopedContractConsumer::class,
                ContainerScopedContractConsumer::class,
                'dependency',
            ],
            'auto-singleton of a class with a derived scope' => [
                static fn (Container $container) => null,
                ContainerDerivedScopeDependencyConsumer::class,
                ContainerDerivedScopeDependencyConsumer::class,
                'dependency',
            ],
            'auto-singleton given a scoped class contextually' => [
                static fn (Container $container) => $container
                    ->when(ContainerScopedContractConsumer::class)
                    ->needs(ContainerImplicitLifetimeContract::class)
                    ->give(ContainerScopedImplicitLifetimeConsumer::class),
                ContainerScopedContractConsumer::class,
                ContainerScopedContractConsumer::class,
                'dependency',
            ],
            'singleton binding' => [
                static fn (Container $container) => $container->singleton(ContainerScopedDependencyConsumer::class),
                ContainerScopedDependencyConsumer::class,
                ContainerScopedDependencyConsumer::class,
                'dependency',
            ],
            'singleton binding of a contract' => [
                static fn (Container $container) => $container->singleton(
                    ContainerImplicitLifetimeContract::class,
                    ContainerScopedDependencyConsumer::class,
                ),
                ContainerImplicitLifetimeContract::class,
                ContainerScopedDependencyConsumer::class,
                'dependency',
            ],
            'singleton binding with a scoped attribute' => [
                static fn (Container $container) => $container->singleton(ContainerExecutionScopedConsumer::class),
                ContainerExecutionScopedConsumer::class,
                ContainerExecutionScopedConsumer::class,
                'value',
            ],
            'singleton binding of a transient class with a scoped attribute' => [
                static fn (Container $container) => $container->singleton(ContainerTransientExecutionScopedConsumer::class),
                ContainerTransientExecutionScopedConsumer::class,
                ContainerTransientExecutionScopedConsumer::class,
                'value',
            ],
            'singleton attribute with a scoped attribute' => [
                static fn (Container $container) => null,
                ContainerSingletonExecutionScopedConsumer::class,
                ContainerSingletonExecutionScopedConsumer::class,
                'value',
            ],
            'auto-singleton of an interface its attributes bind as scoped' => [
                static fn (Container $container) => $container->resolveEnvironmentUsing(static fn (): bool => true),
                ContainerScopedBoundContractConsumer::class,
                ContainerScopedBoundContractConsumer::class,
                'dependency',
            ],
        ];
    }

    public function testWorkerCannotKeepAScopedDependencyThroughAWarmedFreshBinding(): void
    {
        $container = new Container;
        $container->bind(ContainerScopedDependencyConsumer::class);
        $container->alias(ContainerScopedDependencyConsumer::class, 'fresh');
        $container->singleton('worker', fn () => $container->make('fresh'));
        $container->make('fresh');

        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage('[worker] is shared for the lifetime of the worker, but [' . ContainerScopedAttribute::class . ']');
        $container->make('worker');
    }

    public function testScopedInterfaceBoundOnFirstUseCannotBeKeptByAWorker(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(static fn (): bool => true);
        $container->singleton('worker', fn () => $container->make(ContainerScopedBoundContract::class));

        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage('[' . ContainerScopedBoundContract::class . ']');
        $container->make('worker');
    }

    public function testResolvingCallbackCannotCaptureScopedValuesAfterANestedSingletonBuild(): void
    {
        $container = new Container;
        $container->singleton('worker', fn () => new stdClass);
        $container->resolving('worker', function (stdClass $worker) use ($container): void {
            $container->make(ContainerSingletonAttribute::class);
            $worker->dependency = $container->make(ContainerScopedAttribute::class);
        });

        try {
            $container->make('worker');
            $this->fail('The callback captured a scoped dependency.');
        } catch (BindingResolutionException $exception) {
            $this->assertStringContainsString('[worker]', $exception->getMessage());
        }

        $this->assertFalse($container->resolvedShared('worker'));
        $this->assertInstanceOf(ContainerScopedAttribute::class, $container->make(ContainerScopedAttribute::class));
    }

    public function testWorkerFactoryCannotResolveAnExecutionScopedMethodParameter(): void
    {
        $container = new Container;
        $container->singleton('worker', fn () => $container->call(
            static fn (#[ContainerExecutionScopeAttribute] object $current): object => $current,
        ));

        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage('() parameter $current]');
        $container->make('worker');
    }

    public function testOverridingOneScopedParameterDoesNotHideAnotherFromTheWorkerCheck(): void
    {
        $container = new Container;
        $container->singleton('worker', fn () => $container->make(ContainerMultipleScopedParameters::class, ['first' => new stdClass]));

        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage('[' . ContainerMultipleScopedParameters::class . '::__construct() parameter $second]');
        $container->make('worker');
    }

    public function testConcurrentScopedResolutionIsIndependentOfAWorkerBuild(): void
    {
        $container = new Container;
        $container->singleton('worker', static function (): stdClass {
            usleep(5000);

            return new stdClass;
        });

        [, $scoped] = parallel([
            fn () => $container->make('worker'),
            fn () => $container->make(ContainerScopedAttribute::class),
        ]);

        $this->assertInstanceOf(ContainerScopedAttribute::class, $scoped);
    }

    public function testWorkerSharedLifetimesAreRejectedBeforeTheClassIsBuilt(): void
    {
        $container = new Container;
        $container->whenHasAttribute(
            ContainerExecutionScopeAttribute::class,
            static fn () => throw new LogicException('The scoped dependency was resolved.'),
        );

        $this->expectException(BindingResolutionException::class);

        $container->make(ContainerSingletonExecutionScopedConsumer::class);
    }

    public function testSingletonBindingRejectsAScopedConcrete(): void
    {
        $container = new Container;
        $container->singleton(ContainerImplicitLifetimeContract::class, ContainerScopedScopedDependencyConsumer::class);

        // The concrete's own scoped dependency is fine, so the binding is what gets reported.
        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage(
            '[' . ContainerImplicitLifetimeContract::class . '] is registered as a singleton, but its concrete ['
            . ContainerScopedScopedDependencyConsumer::class . '] is scoped to one request or job.'
        );

        $container->make(ContainerImplicitLifetimeContract::class);
    }

    public function testScopedAndFreshLifetimesAcceptScopedConstructorDependencies(): void
    {
        $container = new Container;

        $scoped = $container->make(ContainerScopedScopedDependencyConsumer::class);
        $this->assertSame($container->make(ContainerScopedAttribute::class), $scoped->dependency);

        $container->scoped(ContainerImplicitLifetimeContract::class, ContainerScopedDependencyConsumer::class);
        $this->assertSame(
            $container->make(ContainerImplicitLifetimeContract::class),
            $container->make(ContainerImplicitLifetimeContract::class),
        );

        $container->bind(ContainerScopedDependencyConsumer::class);
        $this->assertNotSame(
            $container->make(ContainerScopedDependencyConsumer::class),
            $container->make(ContainerScopedDependencyConsumer::class),
        );
    }

    public function testWorkerSharedLifetimesAcceptDependenciesThatAreNotResolvedAsScoped(): void
    {
        $container = new Container;
        $dependency = new ContainerScopedAttribute;

        // A build with parameters is never kept.
        $this->assertSame(
            $dependency,
            $container->make(ContainerDerivedScopeDependencyConsumer::class, [
                'dependency' => new ContainerExecutionScopedConsumer($dependency),
            ])->dependency->value,
        );

        // An unbound optional dependency keeps its default.
        $optional = $container->make(ContainerOptionalScopedDependencyConsumer::class);
        $this->assertNull($optional->dependency);
        $this->assertSame($optional, $container->make(ContainerOptionalScopedDependencyConsumer::class));

        $container->instance(ContainerScopedAttribute::class, $dependency);
        $this->assertSame($dependency, $container->make(ContainerScopedDependencyConsumer::class)->dependency);

        // A contextual closure supplies its own value.
        $container->when(ContainerScopedContractConsumer::class)
            ->needs(ContainerImplicitLifetimeContract::class)
            ->give(static fn (): ContainerImplicitLifetimeContract => new ContainerOrdinaryImplicitLifetimeConsumer);
        $container->scoped(ContainerImplicitLifetimeContract::class, ContainerOrdinaryImplicitLifetimeConsumer::class);

        $this->assertSame(
            $container->make(ContainerScopedContractConsumer::class),
            $container->make(ContainerScopedContractConsumer::class),
        );
    }

    public function testTransientAndSelfBuildingMarkersExcludeDerivedExecutionScope(): void
    {
        $container = new Container;

        $this->assertFalse($container->isScoped(ContainerTransientExecutionScopedConsumer::class));
        $this->assertNotSame(
            $container->make(ContainerTransientExecutionScopedConsumer::class),
            $container->make(ContainerTransientExecutionScopedConsumer::class),
        );
        $this->assertFalse($container->isScoped(ContainerSelfBuildingExecutionScopedConsumer::class));
        $this->assertNotSame(
            $container->make(ContainerSelfBuildingExecutionScopedConsumer::class),
            $container->make(ContainerSelfBuildingExecutionScopedConsumer::class),
        );
    }

    public function testParameterizedBuildsBypassDerivedExecutionScope(): void
    {
        $container = new Container;
        $firstValue = new stdClass;
        $secondValue = new stdClass;

        $first = $container->make(ContainerExecutionScopedConsumer::class, ['value' => $firstValue]);
        $second = $container->make(ContainerExecutionScopedConsumer::class, ['value' => $secondValue]);

        $this->assertNotSame($first, $second);
        $this->assertSame($firstValue, $first->value);
        $this->assertSame($secondValue, $second->value);
    }

    public function testDerivedScopeDoesNotChangeAttributeBindingsOrCacheArbitraryKeys(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn (): bool => true);
        $buildRecipes = new ReflectionProperty(Container::class, 'buildRecipes');
        $scopedTypes = new ReflectionProperty(Container::class, 'checkedForSingletonOrScopedAttributes');
        $recipeCount = count($buildRecipes->getValue());
        $scopedTypeCount = count($scopedTypes->getValue($container));

        $this->assertFalse($container->isScoped('execution-scoped-service'));
        $this->assertCount($recipeCount, $buildRecipes->getValue());
        $this->assertCount($scopedTypeCount, $scopedTypes->getValue($container));

        $first = $container->make(ContainerExecutionScopedBinding::class);
        $second = $container->make(ContainerExecutionScopedBinding::class);

        $this->assertInstanceOf(ContainerBoundExecutionScopedConsumer::class, $first);
        $this->assertNotSame($first, $second);
        $this->assertFalse($container->isScoped(ContainerExecutionScopedBinding::class));
    }

    public function testTransientBindingsOwnTheLifetimeOfTheirConcrete(): void
    {
        $container = new Container;
        $container->bind(ContainerImplicitLifetimeContract::class, ContainerBoundExecutionScopedConsumer::class);

        $first = $container->make(ContainerImplicitLifetimeContract::class);
        $second = $container->make(ContainerImplicitLifetimeContract::class);

        $this->assertNotSame($first, $second);
        $this->assertArrayNotHasKey(
            ContainerBoundExecutionScopedConsumer::class,
            (new ReflectionProperty($container, 'autoSingletons'))->getValue($container),
        );

        $this->assertFalse($container->resolvedScoped(ContainerBoundExecutionScopedConsumer::class));
    }

    public function testTransientBindingDoesNotAdoptAPriorImplicitConcreteLifetime(): void
    {
        foreach ([ContainerBoundExecutionScopedConsumer::class, ContainerOrdinaryImplicitLifetimeConsumer::class] as $concrete) {
            $container = new Container;
            $container->bind(ContainerImplicitLifetimeContract::class, $concrete);

            $direct = $container->make($concrete);
            $first = $container->make(ContainerImplicitLifetimeContract::class);
            $second = $container->make(ContainerImplicitLifetimeContract::class);

            $this->assertNotSame($direct, $first);
            $this->assertNotSame($direct, $second);
            $this->assertNotSame($first, $second);
        }
    }

    public function testFirstResolutionHonorsTheLifetimeOfAnAttributeBinding(): void
    {
        foreach ([IsSingleton::class, IsScoped::class] as $contract) {
            $container = new Container;
            $container->resolveEnvironmentUsing(static fn (): bool => true);
            $this->assertSame($container->makeTransient($contract), $container->make($contract));

            $container = new Container;
            $container->resolveEnvironmentUsing(static fn (): bool => true);
            $container->bind('service', $contract);
            $this->assertSame($container->make('service'), $container->make($contract));
        }
    }

    public function testExplicitConcreteLifetimesApplyThroughTransientBindings(): void
    {
        $singletonContainer = new Container;
        $singletonContainer->bind(
            ContainerImplicitLifetimeContract::class,
            ContainerSingletonAttribute::class,
        );

        $singleton = $singletonContainer->make(ContainerImplicitLifetimeContract::class);

        $this->assertSame($singleton, $singletonContainer->make(ContainerImplicitLifetimeContract::class));
        $this->assertSame($singleton, $singletonContainer->make(ContainerSingletonAttribute::class));

        $scopedContainer = new Container;
        $scopedContainer->bind(
            ContainerImplicitLifetimeContract::class,
            ContainerScopedExecutionScopedConsumer::class,
        );

        $scoped = $scopedContainer->make(ContainerImplicitLifetimeContract::class);

        $this->assertSame($scoped, $scopedContainer->make(ContainerImplicitLifetimeContract::class));
        $this->assertSame($scoped, $scopedContainer->make(ContainerScopedExecutionScopedConsumer::class));

        $scopedContainer->forgetScopedInstances();

        $this->assertNotSame($scoped, $scopedContainer->make(ContainerImplicitLifetimeContract::class));
    }

    public function testExplicitBindingKeysRetainTheirOwnLifetimes(): void
    {
        $outerSingletonContainer = new Container;
        $outerSingletonContainer->singleton(
            ContainerImplicitLifetimeContract::class,
            ContainerOrdinaryImplicitLifetimeConsumer::class,
        );

        $outerSingleton = $outerSingletonContainer->make(ContainerImplicitLifetimeContract::class);

        $this->assertSame(
            $outerSingleton,
            $outerSingletonContainer->make(ContainerImplicitLifetimeContract::class),
        );
        $this->assertNotSame(
            $outerSingleton,
            $outerSingletonContainer->make(ContainerOrdinaryImplicitLifetimeConsumer::class),
        );

        $concreteSingletonContainer = new Container;
        $concreteSingletonContainer->bind(
            ContainerImplicitLifetimeContract::class,
            ContainerOrdinaryImplicitLifetimeConsumer::class,
        );
        $concreteSingletonContainer->singleton(ContainerOrdinaryImplicitLifetimeConsumer::class);

        $concreteSingleton = $concreteSingletonContainer->make(ContainerOrdinaryImplicitLifetimeConsumer::class);

        $this->assertSame(
            $concreteSingleton,
            $concreteSingletonContainer->make(ContainerImplicitLifetimeContract::class),
        );
        $this->assertSame(
            $concreteSingleton,
            $concreteSingletonContainer->make(ContainerImplicitLifetimeContract::class),
        );
    }

    public function testSingletonWithBind(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(fn ($environments) => true);

        $original = $container->make(IsSingleton::class);
        $new = $container->make(IsSingleton::class);

        $this->assertSame($original, $new);
    }

    public function testWithFactoryHasDependency(): void
    {
        $container = new Container;
        $_SERVER['__withFactory.email'] = 'taylor@laravel.com';
        $_SERVER['__withFactory.userId'] = 999;

        $container->bind(RequestDtoDependencyContract::class, RequestDtoDependency::class);
        $r = $container->make(RequestDto::class);

        $this->assertInstanceOf(RequestDto::class, $r);
        $this->assertEquals(999, $r->userId);
        $this->assertSame('taylor@laravel.com', $r->email);
    }

    public function testContainerCanCatchCircularDependency(): void
    {
        $this->expectException(CircularDependencyException::class);

        $container = new Container;
        $container->get(CircularAStub::class);
    }

    public function testCircularDependencyExceptionContainsFullChain(): void
    {
        $container = new Container;

        try {
            $container->make(CircularAStub::class);
            $this->fail('Expected CircularDependencyException was not thrown.');
        } catch (CircularDependencyException $e) {
            $this->assertSame([
                CircularAStub::class,
                CircularBStub::class,
                CircularCStub::class,
                CircularAStub::class,
            ], $e->getDependencyChain());

            $this->assertStringContainsString('Circular dependency detected:', $e->getMessage());
            $this->assertStringContainsString(CircularAStub::class, $e->getMessage());
            $this->assertStringContainsString(CircularBStub::class, $e->getMessage());
            $this->assertStringContainsString(CircularCStub::class, $e->getMessage());
        }
    }

    public function testCallDoesNotFalsePositiveCircularDependency(): void
    {
        $container = new Container;

        // Use a non-shared binding so the class is NOT cached — this covers
        // the case where cache early-returns can't save us.
        $container->bind(CallMakesServiceStub::class);

        $result = $container->call([new CallMakesServiceStub($container), 'handle']);

        // call() pushes CallMakesServiceStub to the build stack for contextual
        // binding lookup. handle() then resolves the same class via make().
        // If cycle detection incorrectly checked the build stack instead of the
        // dedicated resolving stack, this would throw CircularDependencyException.
        $this->assertInstanceOf(CallMakesServiceStub::class, $result);
    }

    public function testCircularDependencyThroughContextualBindingIsDetected(): void
    {
        $this->expectException(CircularDependencyException::class);

        $container = new Container;

        // ContextualCircularA needs ContextualCircularInterface.
        // Contextual binding gives ContextualCircularC (which depends on A).
        // Cycle: A → Interface(contextual→C) → A
        // The contextual resolution skips the resolving stack push, but the
        // non-contextual re-entry to A must still be caught.
        $container->when(ContextualCircularA::class)
            ->needs(ContextualCircularInterface::class)
            ->give(ContextualCircularC::class);

        $container->make(ContextualCircularA::class);
    }

    public function testDepthLimitFailureDoesNotMutateResolutionState(): void
    {
        $container = new ContainerStateInspectionStub;
        $container->setResolutionDepth($container->resolutionLimit());

        try {
            $container->make(ContainerConcreteStub::class);
            $this->fail('Expected the resolution depth limit to be enforced.');
        } catch (CircularDependencyException $exception) {
            $this->assertStringContainsString('Maximum resolution depth', $exception->getMessage());
        }

        $this->assertSame($container->resolutionLimit(), $container->resolutionDepth());
        $this->assertSame([], $container->resolvingStack());
        $this->assertSame([], $container->parameterOverrideStack());

        $container->setResolutionDepth(0);

        $this->assertInstanceOf(ContainerConcreteStub::class, $container->make(ContainerConcreteStub::class));
    }

    // --- Auto-singleton behavior tests ---

    public function testAutoSingletonCachesUnboundConcreteClass(): void
    {
        $container = new Container;

        $first = $container->make(AutoSingletonStub::class);
        $second = $container->make(AutoSingletonStub::class);

        $this->assertSame($first, $second);
    }

    public function testMakeTransientIgnoresAutoSingletonWithoutReplacingIt(): void
    {
        $container = new Container;

        $shared = $container->make(MakeTransientStub::class);
        $first = $container->makeTransient(MakeTransientStub::class);
        $second = $container->makeTransient(MakeTransientStub::class);

        $this->assertNotSame($shared, $first);
        $this->assertNotSame($first, $second);
        $this->assertSame($shared, $container->make(MakeTransientStub::class));
    }

    public function testMakeTransientPreservesExplicitLifetimes(): void
    {
        $singletonContainer = new Container;
        $singletonContainer->singleton(MakeTransientStub::class);
        $singleton = $singletonContainer->makeTransient(MakeTransientStub::class);

        $this->assertSame($singleton, $singletonContainer->makeTransient(MakeTransientStub::class));

        $scopedContainer = new Container;
        $scopedContainer->scoped(MakeTransientStub::class);
        $scoped = $scopedContainer->makeTransient(MakeTransientStub::class);

        $this->assertSame($scoped, $scopedContainer->makeTransient(MakeTransientStub::class));

        $singletonAttributeContainer = new Container;
        $singletonAttribute = $singletonAttributeContainer->makeTransient(ContainerSingletonAttribute::class);

        $this->assertSame(
            $singletonAttribute,
            $singletonAttributeContainer->makeTransient(ContainerSingletonAttribute::class),
        );

        $scopedAttributeContainer = new Container;
        $scopedAttribute = $scopedAttributeContainer->makeTransient(ContainerScopedAttribute::class);

        $this->assertSame(
            $scopedAttribute,
            $scopedAttributeContainer->makeTransient(ContainerScopedAttribute::class),
        );

        $instanceContainer = new Container;
        $instance = new MakeTransientStub;
        $instanceContainer->instance(MakeTransientStub::class, $instance);

        $this->assertSame($instance, $instanceContainer->makeTransient(MakeTransientStub::class));

        $boundContainer = new Container;
        $boundContainer->bind(MakeTransientStub::class);

        $this->assertNotSame(
            $boundContainer->makeTransient(MakeTransientStub::class),
            $boundContainer->makeTransient(MakeTransientStub::class),
        );
    }

    public function testMakeTransientOverridesDerivedExecutionScopePerCall(): void
    {
        $container = new Container;

        $first = $container->makeTransient(ContainerExecutionScopedConsumer::class);
        $second = $container->makeTransient(ContainerExecutionScopedConsumer::class);

        $this->assertNotSame($first, $second);
        $this->assertNotSame($first->value, $second->value);

        $scoped = $container->make(ContainerExecutionScopedConsumer::class);

        $this->assertNotSame($second, $scoped);
        $this->assertSame($scoped, $container->make(ContainerExecutionScopedConsumer::class));
    }

    public function testMakeTransientHonorsLifetimeRegisteredBeforeResolution(): void
    {
        $container = new Container;
        $registered = false;
        $container->beforeResolving(
            MakeTransientStub::class,
            function (string $abstract, array $parameters, Container $container) use (&$registered): void {
                if ($registered) {
                    return;
                }

                $registered = true;
                $container->singleton($abstract);
            },
        );

        $shared = $container->makeTransient(MakeTransientStub::class);

        $this->assertSame($shared, $container->makeTransient(MakeTransientStub::class));
    }

    public function testMakeTransientResolvesAliasesBeforeDeterminingTheLifetime(): void
    {
        $container = new Container;
        $container->singleton('make-transient', fn (): MakeTransientStub => new MakeTransientStub);
        $container->alias('make-transient', MakeTransientStub::class);

        $shared = $container->make('make-transient');

        $this->assertSame($shared, $container->makeTransient(MakeTransientStub::class));
    }

    public function testMakeTransientHonorsContainerHooks(): void
    {
        $container = new Container;
        $callbacks = [];

        $container->beforeResolving(
            MakeTransientStub::class,
            function () use (&$callbacks): void {
                $callbacks[] = 'before';
            },
        );
        $container->extend(MakeTransientStub::class, function (MakeTransientStub $instance): MakeTransientStub {
            $instance->marks[] = 'extended';

            return $instance;
        });
        $container->resolving(MakeTransientStub::class, function () use (&$callbacks): void {
            $callbacks[] = 'resolving';
        });
        $container->afterResolving(MakeTransientStub::class, function () use (&$callbacks): void {
            $callbacks[] = 'after';
        });

        $instance = $container->makeTransient(MakeTransientStub::class);

        $this->assertSame(['extended'], $instance->marks);
        $this->assertSame(['before', 'resolving', 'after'], $callbacks);
        $this->assertTrue($container->resolved(MakeTransientStub::class));
    }

    public function testMakeTransientPreservesNestedDependencyLifetimes(): void
    {
        $container = new Container;

        $first = $container->makeTransient(MakeTransientConsumerStub::class);
        $second = $container->makeTransient(MakeTransientConsumerStub::class);

        $this->assertNotSame($first, $second);
        $this->assertSame($first->dependency, $second->dependency);
    }

    public function testTransientClassIsNotAutoSingletoned(): void
    {
        $container = new Container;

        $first = $container->make(TransientStub::class);
        $second = $container->get(TransientStub::class);

        $this->assertNotSame($first, $second);
    }

    public function testTransientLifetimeIsInheritedBySubclasses(): void
    {
        $container = new Container;

        $first = $container->make(TransientChildStub::class);
        $second = $container->make(TransientChildStub::class);

        $this->assertNotSame($first, $second);
    }

    public function testTransientClassCanBeExplicitlySingletoned(): void
    {
        $container = new Container;
        $container->singleton(TransientStub::class);

        $first = $container->make(TransientStub::class);
        $second = $container->make(TransientStub::class);

        $this->assertSame($first, $second);
    }

    public function testTransientClassCanBeExplicitlyScoped(): void
    {
        $container = new Container;
        $container->scoped(TransientStub::class);

        $first = $container->make(TransientStub::class);
        $second = $container->make(TransientStub::class);

        $this->assertSame($first, $second);
    }

    public function testTransientClassCanBeRegisteredAsAnInstance(): void
    {
        $container = new Container;
        $instance = new TransientStub;
        $container->instance(TransientStub::class, $instance);

        $this->assertSame($instance, $container->make(TransientStub::class));
    }

    public function testTransientClassExtendersRunForEveryInstance(): void
    {
        $container = new Container;
        $container->extend(TransientStub::class, function (TransientStub $instance): TransientStub {
            $instance->marks[] = 'extended';

            return $instance;
        });

        $first = $container->make(TransientStub::class);
        $second = $container->make(TransientStub::class);

        $this->assertNotSame($first, $second);
        $this->assertSame(['extended'], $first->marks);
        $this->assertSame(['extended'], $second->marks);
    }

    public function testAutoSingletonSkippedWhenParametersProvided(): void
    {
        $container = new Container;

        $first = $container->make(AutoSingletonWithParamStub::class, ['value' => 'a']);
        $second = $container->make(AutoSingletonWithParamStub::class, ['value' => 'b']);

        $this->assertNotSame($first, $second);
        $this->assertSame('a', $first->value);
        $this->assertSame('b', $second->value);
    }

    public function testAutoSingletonSkippedWhenExplicitlyBound(): void
    {
        $container = new Container;
        $container->bind(AutoSingletonStub::class);

        $first = $container->make(AutoSingletonStub::class);
        $second = $container->make(AutoSingletonStub::class);

        $this->assertNotSame($first, $second);
    }

    public function testForgetInstanceClearsAutoSingleton(): void
    {
        $container = new Container;

        $first = $container->make(AutoSingletonStub::class);
        $container->forgetInstance(AutoSingletonStub::class);
        $second = $container->make(AutoSingletonStub::class);

        $this->assertNotSame($first, $second);
    }

    public function testForgetInstancesClearsAutoSingletons(): void
    {
        $container = new Container;

        $first = $container->make(AutoSingletonStub::class);
        $container->forgetInstances();
        $second = $container->make(AutoSingletonStub::class);

        $this->assertNotSame($first, $second);
    }

    public function testFlushClearsAutoSingletons(): void
    {
        $container = new Container;

        $first = $container->make(AutoSingletonStub::class);
        $container->flush();
        $second = $container->make(AutoSingletonStub::class);

        $this->assertNotSame($first, $second);
    }

    public function testSelfBuildingClassIsNotAutoSingletoned(): void
    {
        $container = new Container;
        $_SERVER['__selfBuilding.counter'] = 1;

        $first = $container->make(SelfBuildingCounterStub::class);
        $this->assertSame(1, $first->value);

        $_SERVER['__selfBuilding.counter'] = 2;

        $second = $container->make(SelfBuildingCounterStub::class);
        $this->assertSame(2, $second->value);
        $this->assertNotSame($first, $second);

        unset($_SERVER['__selfBuilding.counter']);
    }

    public function testSelfBuildingClassCanBeExplicitlySingletoned(): void
    {
        $container = new Container;
        $_SERVER['__selfBuilding.counter'] = 1;

        $container->singleton(SelfBuildingCounterStub::class);

        $first = $container->make(SelfBuildingCounterStub::class);
        $_SERVER['__selfBuilding.counter'] = 2;
        $second = $container->make(SelfBuildingCounterStub::class);

        $this->assertSame($first, $second);
        $this->assertSame(1, $second->value);

        unset($_SERVER['__selfBuilding.counter']);
    }

    public function testSelfBuildingClassCanBeExplicitlyBound(): void
    {
        $container = new Container;

        $container->bind(SelfBuildingBuildStub::class);

        $first = $container->make(SelfBuildingBuildStub::class);
        $second = $container->make(SelfBuildingBuildStub::class);

        $this->assertSame('factory', $first->value);
        $this->assertSame('factory', $second->value);
        $this->assertNotSame($first, $second);
    }

    public function testExplicitClosureBindingTakesPrecedenceOverSelfBuildingFactory(): void
    {
        $container = new Container;

        $container->bind(
            SelfBuildingBuildStub::class,
            fn () => new SelfBuildingBuildStub('closure')
        );

        $this->assertSame('closure', $container->make(SelfBuildingBuildStub::class)->value);
    }

    public function testInterfaceBindingDispatchesSelfBuildingFactory(): void
    {
        $container = new Container;

        $container->bind(SelfBuildingContractStub::class, SelfBuildingBuildStub::class);

        $this->assertSame('factory', $container->make(SelfBuildingContractStub::class)->value);
    }

    public function testBuildDirectlyConstructsSelfBuildingClass(): void
    {
        $container = new Container;

        $instance = $container->build(SelfBuildingBuildStub::class);

        $this->assertSame('constructor', $instance->value);
    }

    public function testBuildWithDirectlyConstructsSelfBuildingClassWithOverrides(): void
    {
        $container = new Container;

        $instance = $container->buildWith(SelfBuildingBuildStub::class, ['value' => 'override']);

        $this->assertSame('override', $instance->value);
    }

    public function testBuildWithKeepsSelfBuildingClassOnContextualBuildStack(): void
    {
        $container = new Container;
        $container->when(SelfBuildingContextualBuildStub::class)
            ->needs('$value')
            ->give('contextual');

        $instance = $container->buildWith(SelfBuildingContextualBuildStub::class);

        $this->assertSame('contextual', $instance->value);
    }
}

class CircularAStub
{
    public function __construct(CircularBStub $b)
    {
    }
}

class CircularBStub
{
    public function __construct(CircularCStub $c)
    {
    }
}

class CircularCStub
{
    public function __construct(CircularAStub $a)
    {
    }
}

class ContainerConcreteStub
{
}

interface IContainerContractStub
{
}

class ContainerImplementationStub implements IContainerContractStub
{
}

class ContainerImplementationStubTwo implements IContainerContractStub
{
}

class ContainerDependentStub
{
    public $impl;

    public function __construct(IContainerContractStub $impl)
    {
        $this->impl = $impl;
    }
}

class ContainerNestedDependentStub
{
    public $inner;

    public function __construct(ContainerDependentStub $inner)
    {
        $this->inner = $inner;
    }
}

class ContainerDefaultValueStub
{
    public $stub;

    public $default;

    public function __construct(ContainerConcreteStub $stub, $default = 'taylor')
    {
        $this->stub = $stub;
        $this->default = $default;
    }
}

class ContainerClassWithDefaultValueStub
{
    public function __construct(
        public ?ContainerConcreteStub $noDefault,
        public ?ContainerConcreteStub $default = null,
    ) {
    }
}

class ContainerMixedPrimitiveStub
{
    public $first;

    public $last;

    public $stub;

    public function __construct($first, ContainerConcreteStub $stub, $last)
    {
        $this->stub = $stub;
        $this->last = $last;
        $this->first = $first;
    }
}

class ContainerInjectVariableStub
{
    public function __construct(
        ContainerConcreteStub $concrete,
        public $something,
    ) {
    }
}

class ContainerInjectVariableStubWithInterfaceImplementation implements IContainerContractStub
{
    public function __construct(
        ContainerConcreteStub $concrete,
        public $something,
    ) {
    }
}

class ContainerContextualBindingCallTarget
{
    public function __construct()
    {
    }

    public function work(IContainerContractStub $stub)
    {
        return $stub;
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
class ContainerCurrentResolvingAttribute
{
}

class ContainerCurrentResolvingConcrete
{
    public string $currentlyResolving;

    public function __construct(
        #[ContainerCurrentResolvingAttribute]
        string $currentlyResolving
    ) {
        $this->currentlyResolving = $currentlyResolving;
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
class ContainerNullContextualAttribute implements ContextualAttribute
{
    public static function resolve(): mixed
    {
        return null;
    }
}

class ContainerContextualNullFallbacks
{
    public function __construct(
        #[ContainerNullContextualAttribute]
        public ?string $bound,
        #[ContainerNullContextualAttribute]
        public ?string $default = 'default value',
    ) {
    }
}

#[Singleton]
class ContainerSingletonAttribute
{
}

#[Scoped]
class ContainerScopedAttribute
{
}

#[Attribute(Attribute::TARGET_PARAMETER)]
class ContainerExecutionScopeAttribute implements ExecutionScopedAttribute
{
    public static int $classifications = 0;

    public function __construct(public bool $executionScoped = true)
    {
    }

    public function isExecutionScoped(): bool
    {
        ++self::$classifications;

        return $this->executionScoped;
    }

    public static function resolve(): stdClass
    {
        return new stdClass;
    }
}

class ContainerExecutionScopedConsumer
{
    public function __construct(
        #[ContainerExecutionScopeAttribute]
        public readonly object $value,
    ) {
    }
}

class ContainerMultipleScopedParameters implements Transient
{
    /**
     * Create a consumer with two execution-scoped inputs.
     */
    public function __construct(
        #[ContainerExecutionScopeAttribute]
        public object $first,
        #[ContainerExecutionScopeAttribute]
        public object $second,
    ) {
    }
}

class ContainerStaticContextualConsumer
{
    public function __construct(
        #[ContainerExecutionScopeAttribute(false)]
        public readonly object $value,
    ) {
    }
}

#[Singleton]
class ContainerSingletonExecutionScopedConsumer extends ContainerExecutionScopedConsumer
{
}

class ContainerScopedDependencyConsumer
{
    /**
     * Create a consumer of a class marked as scoped.
     */
    public function __construct(public readonly ContainerScopedAttribute $dependency)
    {
    }
}

abstract class ContainerPlugin extends ContainerExecutionScopedConsumer
{
}

class ContainerPluginConsumer
{
    public function __construct(ContainerPlugin ...$plugins)
    {
    }
}

#[Scoped]
class ContainerScopedScopedDependencyConsumer extends ContainerScopedDependencyConsumer
{
}

class ContainerOptionalScopedDependencyConsumer
{
    /**
     * Create a consumer with an optional dependency on a class marked as scoped.
     */
    public function __construct(public readonly ?ContainerScopedAttribute $dependency = null)
    {
    }
}

class ContainerScopedContractConsumer
{
    /**
     * Create a consumer of a contract.
     */
    public function __construct(public readonly ContainerImplicitLifetimeContract $dependency)
    {
    }
}

#[Bind(ContainerScopedBoundImplementation::class)]
#[Scoped]
interface ContainerScopedBoundContract
{
}

class ContainerScopedBoundImplementation implements ContainerScopedBoundContract
{
}

class ContainerScopedBoundContractConsumer
{
    /**
     * Create a consumer of an interface its attributes bind as scoped.
     */
    public function __construct(public readonly ContainerScopedBoundContract $dependency)
    {
    }
}

class ContainerDerivedScopeDependencyConsumer
{
    /**
     * Create a consumer of a class that derives its scope from its constructor.
     */
    public function __construct(public readonly ContainerExecutionScopedConsumer $dependency)
    {
    }
}

#[Scoped]
class ContainerScopedExecutionScopedConsumer extends ContainerExecutionScopedConsumer
{
}

class ContainerTransientExecutionScopedConsumer extends ContainerExecutionScopedConsumer implements Transient
{
}

class ContainerSelfBuildingExecutionScopedConsumer extends ContainerExecutionScopedConsumer implements SelfBuilding
{
    public static function newInstance(): self
    {
        return new self(new stdClass);
    }
}

#[Bind(ContainerBoundExecutionScopedConsumer::class)]
interface ContainerExecutionScopedBinding
{
}

interface ContainerImplicitLifetimeContract
{
}

class ContainerBoundExecutionScopedConsumer extends ContainerExecutionScopedConsumer implements ContainerExecutionScopedBinding, ContainerImplicitLifetimeContract
{
}

class ContainerOrdinaryImplicitLifetimeConsumer implements ContainerImplicitLifetimeContract
{
}

#[Scoped]
class ContainerScopedImplicitLifetimeConsumer implements ContainerImplicitLifetimeContract
{
}

#[Bind(ContainerSingletonAttribute::class, environments: ['foo', ContainerTestEnvironments::Bar])]
interface ContainerBindSingletonTestInterface
{
}

enum ContainerTestEnvironments: string
{
    case Bar = 'bar';
}

#[Bind(ContainerScopedAttribute::class, environments: ['test'])]
#[Bind(ContainerScopedAttribute::class, environments: ['test2'])]
interface ContainerBindScopedTestInterface
{
}

#[Bind(WildcardConcrete::class)]
interface WildcardOnlyInterface
{
}

class WildcardConcrete implements WildcardOnlyInterface
{
}

// The order of these attributes matters because we want to ensure we only fallback to '*' when there's no more specific environment.
#[Bind(FallbackConcrete::class)]
#[Bind(ProdConcrete::class, environments: 'prod')]
interface WildcardAndProdInterface
{
}

class FallbackConcrete implements WildcardAndProdInterface
{
}
class ProdConcrete implements WildcardAndProdInterface
{
}

#[Bind(CliConcrete::class, environments: 'cli')]
interface CliOnlyInterface
{
}

class CliConcrete implements CliOnlyInterface
{
}

#[Bind(BadConcrete::class, environments: [])]
interface EmptyEnvInterface
{
}

class BadConcrete implements EmptyEnvInterface
{
}

#[Bind(ProdConcrete::class, environments: 'prod')]
interface ProdEnvOnlyInterface
{
}

#[Bind(ProdConcrete::class, environments: 'prod')]
#[Bind(DevConcrete::class, environments: 'dev')]
interface MultiEnvInterface
{
}

class DevConcrete implements MultiEnvInterface
{
}

#[Bind(OriginalConcrete::class)]
interface OverrideInterface
{
}

class OriginalConcrete implements OverrideInterface
{
}

class AltConcrete implements OverrideInterface
{
}

#[Bind(IsScopedConcrete::class)]
#[Scoped]
interface IsScoped
{
}

class IsScopedConcrete implements IsScoped
{
}

#[Bind(IsScopedConcrete::class)]
#[Singleton]
interface IsSingleton
{
}

class RequestDto implements SelfBuilding
{
    public function __construct(
        public readonly int $userId,
        public readonly string $email,
    ) {
    }

    public static function newInstance(RequestDtoDependencyContract $dependency): self
    {
        return new self(
            $dependency->userId,
            $_SERVER['__withFactory.email'],
        );
    }
}

interface RequestDtoDependencyContract
{
}

class RequestDtoDependency implements RequestDtoDependencyContract
{
    public int $userId;

    public function __construct()
    {
        $this->userId = $_SERVER['__withFactory.userId'];
    }
}

class CallMakesServiceStub
{
    public function __construct(
        private Container $container,
    ) {
    }

    /**
     * Resolves the same class that call() pushes to the build stack.
     * This must NOT trigger a false-positive circular dependency.
     */
    public function handle(): static
    {
        return $this->container->make(static::class);
    }
}

interface ContextualCircularInterface
{
}

class ContextualCircularA
{
    public function __construct(
        public readonly ContextualCircularInterface $dependency,
    ) {
    }
}

class ContextualCircularC implements ContextualCircularInterface
{
    public function __construct(
        public readonly ContextualCircularA $a,
    ) {
    }
}

class ContainerInheritedConstructorParentStub
{
    public function __construct(
        public readonly string $value,
    ) {
    }
}

class ContainerInheritedConstructorChildStub extends ContainerInheritedConstructorParentStub
{
}

class ContainerFlushStateBuildRecipeStub
{
}

class AutoSingletonStub
{
}

class AutoSingletonWithParamStub
{
    public function __construct(
        public readonly string $value,
    ) {
    }
}

class MakeTransientStub
{
    public array $marks = [];
}

class MakeTransientDependencyStub
{
}

class MakeTransientConsumerStub
{
    public function __construct(
        public readonly MakeTransientDependencyStub $dependency,
    ) {
    }
}

class TransientStub implements Transient
{
    public array $marks = [];
}

class TransientChildStub extends TransientStub
{
}

interface SelfBuildingContractStub
{
}

class SelfBuildingCounterStub implements SelfBuilding
{
    public function __construct(
        public readonly int $value,
    ) {
    }

    public static function newInstance(): self
    {
        return new self($_SERVER['__selfBuilding.counter']);
    }
}

class SelfBuildingBuildStub implements SelfBuilding, SelfBuildingContractStub
{
    public function __construct(
        public readonly string $value = 'constructor',
    ) {
    }

    public static function newInstance(): self
    {
        return new self('factory');
    }
}

class SelfBuildingContextualBuildStub implements SelfBuilding
{
    public function __construct(
        public readonly string $value,
    ) {
    }

    public static function newInstance(): self
    {
        return new self('factory');
    }
}

class ContainerObjectDefaultDependency
{
}

class ContainerObjectDefaultConsumer
{
    public function __construct(
        public readonly ?ContainerObjectDefaultDependency $dependency = new ContainerObjectDefaultDependency,
    ) {
    }
}

class ContainerDefaultValue
{
    public static int $created = 0;

    /**
     * Count evaluations of constructor defaults.
     */
    public function __construct()
    {
        ++self::$created;
    }
}

class ContainerObjectDefaultStub
{
    public function __construct(
        public readonly ContainerDefaultValue $value = new ContainerDefaultValue,
        public readonly array $nested = [new ContainerDefaultValue],
    ) {
    }
}

enum ContainerCachedDefaultEnvironment
{
    case Production;
}

class ContainerCachedDefaultStub
{
    public function __construct(
        public readonly string $name = 'hypervel',
        public readonly ContainerCachedDefaultEnvironment $environment = ContainerCachedDefaultEnvironment::Production,
        public readonly array $options = ['enabled' => true],
    ) {
    }
}

class ContainerVariadicDependencyConsumer
{
    /**
     * @var ContainerConcreteStub[]
     */
    public readonly array $dependencies;

    public function __construct(ContainerConcreteStub ...$dependencies)
    {
        $this->dependencies = $dependencies;
    }
}

class ContainerStateInspectionStub extends Container
{
    public function hasResolutionState(): bool
    {
        return $this->getResolutionState() !== null;
    }

    public function resolutionLimit(): int
    {
        return parent::MAX_RESOLUTION_DEPTH;
    }

    public function resolvingStack(): array
    {
        return $this->getOrCreateResolutionState()->resolvingStack;
    }

    public function parameterOverrideStack(): array
    {
        return $this->getOrCreateResolutionState()->parameterOverrides;
    }

    public function resolutionDepth(): int
    {
        return $this->getOrCreateResolutionState()->depth;
    }

    public function setResolutionDepth(int $depth): void
    {
        $this->getOrCreateResolutionState()->depth = $depth;
    }
}
