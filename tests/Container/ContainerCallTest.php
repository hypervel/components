<?php

declare(strict_types=1);

namespace Hypervel\Tests\Container;

use Attribute;
use Closure;
use Error;
use Hypervel\Container\Attributes\Give;
use Hypervel\Container\BoundMethod;
use Hypervel\Container\Container;
use Hypervel\Container\ParameterRecipe;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Tests\TestCase;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use TypeError;

use function func_get_args;

class ContainerCallTest extends TestCase
{
    public function testCallsAndConstructorsConvertScalarsWithPhpWeakTyping(): void
    {
        $container = new Container;

        $this->assertSame(5, $container->call(static fn (int $id): int => $id, ['id' => '5']));
        $this->assertSame(30, $container->make(ContainerCallTypedScalarStub::class, ['timeout' => '30'])->timeout);

        $this->expectException(TypeError::class);

        $container->call(static fn (int $id): int => $id, ['id' => 'abc']);
    }

    public function testCallWithAtSignBasedClassReferencesWithoutMethodThrowsException(): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessageIsOrContains('Call to undefined function ContainerTestCallStub()');

        $container = new Container;
        $container->call('ContainerTestCallStub');
    }

    public function testCallWithAtSignBasedClassReferences(): void
    {
        $container = new Container;
        $result = $container->call(ContainerTestCallStub::class . '@work', ['foo', 'bar']);
        $this->assertEquals(['foo', 'bar'], $result);

        $container = new Container;
        $result = $container->call(ContainerTestCallStub::class . '@inject');
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);

        $container = new Container;
        $result = $container->call(ContainerTestCallStub::class . '@inject', ['default' => 'foo']);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('foo', $result[1]);

        $container = new Container;
        $result = $container->call(ContainerTestCallStub::class, ['foo', 'bar'], 'work');
        $this->assertEquals(['foo', 'bar'], $result);
    }

    public function testCallWithCallableArray(): void
    {
        $container = new Container;
        $stub = new ContainerTestCallStub;
        $result = $container->call([$stub, 'work'], ['foo', 'bar']);
        $this->assertEquals(['foo', 'bar'], $result);
    }

    public function testCallWithStaticMethodNameString(): void
    {
        $container = new Container;
        $result = $container->call('Hypervel\Tests\Container\ContainerStaticMethodStub::inject');
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testCallWithStaticMethodNameStringOnAnAnonymousClass(): void
    {
        $class = (new class {
            public static function inject(ContainerCallConcreteStub $stub, $default = 'taylor')
            {
                return func_get_args();
            }
        })::class;

        $result = (new Container)->call($class . '::inject');

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testCallWithAtSignBindingContainingDoubleColon(): void
    {
        $container = new Container;
        $container->bind('service::v1', ContainerTestCallStub::class);

        $result = $container->call('service::v1@work');

        $this->assertSame([], $result);
    }

    public function testMagicCallsOnlyReceiveSuppliedArgumentsAndDoNotCacheDynamicNames(): void
    {
        $container = new Container;
        $target = new ContainerMagicCallStub;

        $this->assertSame(['first', 1], $container->call([$target, 'first'], ['id' => 1]));
        $this->assertSame(['second', 2], $container->call(ContainerMagicCallStub::class . '::second', ['id' => 2]));
        $this->assertSame([], (new ReflectionProperty(BoundMethod::class, 'methodRecipes'))->getValue());

        $this->assertSame(['hidden', 3], $container->call(ContainerMagicCallStub::class . '@hidden', ['id' => 3]));
    }

    public function testCallWithGlobalMethodName(): void
    {
        $container = new Container;
        $result = $container->call('Hypervel\Tests\Container\containerTestInject');
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testCallWithBoundMethod(): void
    {
        $container = new Container;
        $container->bindMethod(ContainerTestCallStub::class . '@unresolvable', function ($stub) {
            return $stub->unresolvable('foo', 'bar');
        });
        $result = $container->call(ContainerTestCallStub::class . '@unresolvable');
        $this->assertEquals(['foo', 'bar'], $result);

        $container = new Container;
        $container->bindMethod(ContainerTestCallStub::class . '@unresolvable', function ($stub) {
            return $stub->unresolvable('foo', 'bar');
        });
        $result = $container->call([new ContainerTestCallStub, 'unresolvable']);
        $this->assertEquals(['foo', 'bar'], $result);

        $container = new Container;
        $result = $container->call([new ContainerTestCallStub, 'inject'], ['_stub' => 'foo', 'default' => 'bar']);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('bar', $result[1]);

        $container = new Container;
        $result = $container->call([new ContainerTestCallStub, 'inject'], ['_stub' => 'foo']);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testBoundMethodSubclassCanWrapTheDefaultInvocation(): void
    {
        $method = new class extends BoundMethod {
            /**
             * Wrap the resolved result.
             */
            protected static function callBoundMethod(Container $container, callable|string $callback, mixed $default): mixed
            {
                return [parent::callBoundMethod($container, $callback, $default)];
            }
        };

        $this->assertSame([['foo', 'bar']], $method::call(new Container, ContainerTestCallStub::class . '@work', ['foo', 'bar']));
    }

    public function testBindMethodAcceptsAnArray(): void
    {
        $container = new Container;
        $container->bindMethod([ContainerTestCallStub::class, 'unresolvable'], function ($stub) {
            return $stub->unresolvable('foo', 'bar');
        });
        $result = $container->call(ContainerTestCallStub::class . '@unresolvable');
        $this->assertEquals(['foo', 'bar'], $result);

        $container = new Container;
        $container->bindMethod([ContainerTestCallStub::class, 'unresolvable'], function ($stub) {
            return $stub->unresolvable('foo', 'bar');
        });
        $result = $container->call([new ContainerTestCallStub, 'unresolvable']);
        $this->assertEquals(['foo', 'bar'], $result);
    }

    public function testClosureCallWithInjectedDependency(): void
    {
        $container = new Container;
        $resolved = $container->call(function (ContainerCallConcreteStub $stub): ContainerCallConcreteStub {
            return $stub;
        }, ['foo' => 'bar']);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $resolved);

        $given = new ContainerCallConcreteStub;
        $resolved = $container->call(function (ContainerCallConcreteStub $stub): ContainerCallConcreteStub {
            return $stub;
        }, ['foo' => 'bar', 'stub' => $given]);

        $this->assertSame($given, $resolved);
    }

    public function testCallWithDependencies(): void
    {
        $container = new Container;
        $result = $container->call(function (stdClass $foo, $bar = []) {
            return func_get_args();
        });

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertSame([], $result[1]);

        $result = $container->call(function (stdClass $foo, $bar = []) {
            return func_get_args();
        }, ['bar' => 'taylor']);

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertSame('taylor', $result[1]);

        $stub = new ContainerCallConcreteStub;
        $result = $container->call(function (stdClass $foo, ContainerCallConcreteStub $bar) {
            return func_get_args();
        }, [ContainerCallConcreteStub::class => $stub]);

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertSame($stub, $result[1]);

        // Wrap a function...
        $result = $container->wrap(function (stdClass $foo, $bar = []) {
            return func_get_args();
        }, ['bar' => 'taylor']);

        $this->assertInstanceOf(Closure::class, $result);
        $result = $result();

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testCallWithVariadicDependency(): void
    {
        $stub1 = new ContainerCallConcreteStub;
        $stub2 = new ContainerCallConcreteStub;

        $container = new Container;
        $container->bind(ContainerCallConcreteStub::class, function () use ($stub1, $stub2) {
            return [
                $stub1,
                $stub2,
            ];
        });

        $result = $container->call(function (stdClass $foo, ContainerCallConcreteStub ...$bar) {
            return func_get_args();
        });

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[1]);
        $this->assertSame($stub1, $result[1]);
        $this->assertSame($stub2, $result[2]);
    }

    public function testKeyedVariadicServicesArePassedPositionallyBeforeExtraArguments(): void
    {
        $container = new Container;
        $first = new ContainerCallConcreteStub;
        $second = new ContainerCallConcreteStub;
        $extra = new ContainerCallConcreteStub;
        $container->bind(ContainerCallConcreteStub::class, static fn () => ['first' => $first, 'second' => $second]);

        $resolved = [];
        $container->afterResolvingAttribute(ContainerCallTestLabel::class, static function (ContainerCallTestLabel $label, ContainerCallConcreteStub $service) use (&$resolved): void {
            $resolved[] = $service;
        });

        $target = new ContainerTestCallStub;

        foreach ([[$target, 'services'], $target->services(...)] as $callback) {
            $resolved = [];
            $this->assertSame([$first, $second, $extra], $container->call($callback, ['extra' => $extra]));
            $this->assertSame([$first, $second], $resolved);
        }
    }

    public function testCallWithCallableObject(): void
    {
        $container = new Container;
        $callable = new ContainerCallCallableStub;
        $result = $container->call($callable);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('jeffrey', $result[1]);
    }

    public function testCallWithCallableClassString(): void
    {
        $container = new Container;
        $result = $container->call(ContainerCallCallableClassStringStub::class);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('jeffrey', $result[1]);
        $this->assertInstanceOf(ContainerTestCallStub::class, $result[2]);
    }

    public function testCallWithoutRequiredParamsThrowsException(): void
    {
        $this->expectExceptionObject(new BindingResolutionException('Unable to resolve dependency [Parameter #0 [ <required> $foo ]] in class Hypervel\Tests\Container\ContainerTestCallStub'));

        $container = new Container;
        $container->call(ContainerTestCallStub::class . '@unresolvable');
    }

    public function testCallWithUnnamedParametersThrowsException(): void
    {
        $this->expectExceptionObject(new BindingResolutionException('Unable to resolve dependency [Parameter #0 [ <required> $foo ]] in class Hypervel\Tests\Container\ContainerTestCallStub'));

        $container = new Container;
        $container->call([new ContainerTestCallStub, 'unresolvable'], ['foo', 'bar']);
    }

    public function testMissingArgumentNamesTheDeclaringFunction(): void
    {
        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessageIs('Unable to resolve dependency [Parameter #0 [ <required> string $string ]] in function strlen');

        (new Container)->call('\strlen');
    }

    public function testCallWithoutRequiredParamsOnClosureThrowsException(): void
    {
        $this->expectExceptionObject(new BindingResolutionException('Unable to resolve dependency [Parameter #0 [ <required> $foo ]] in class Hypervel\Tests\Container\ContainerCallTest'));

        $container = new Container;
        $container->call(function ($foo, $bar = 'default'): mixed {
            return $foo;
        });
    }

    public function testCallWithoutRequiredParamsOnUnscopedClosureThrowsException(): void
    {
        $container = new Container;
        $closure = Closure::bind(static function ($foo): void {
        }, null, null);

        try {
            $container->call($closure);
            $this->fail('Expected the unresolvable closure dependency to throw.');
        } catch (BindingResolutionException $exception) {
            $this->assertStringContainsString(
                'Unable to resolve dependency [Parameter #0 [ <required> $foo ]]',
                $exception->getMessage(),
            );
            $this->assertStringContainsString('in function {closure:', $exception->getMessage());
        }
    }

    public function testCallCleansUpBuildStackAfterException(): void
    {
        $container = new Container;

        $container->when(ContainerCallFailingStub::class)
            ->needs(ContainerCallConcreteStub::class)
            ->give(ContainerCallContextualConcreteStub::class);

        try {
            $container->call([new ContainerCallFailingStub, 'handle']);

            $this->fail('Expected the callback to throw an exception.');
        } catch (RuntimeException $exception) {
            // Expected.
            $this->assertSame('Expected.', $exception->getMessage());
        }

        $this->assertNull($container->currentlyResolving());

        $dependency = $container->make(ContainerCallConcreteStub::class);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $dependency);
        $this->assertNotInstanceOf(ContainerCallContextualConcreteStub::class, $dependency);
    }

    public function testCallWithNullableClassParameterDefaultValue(): void
    {
        $container = new Container;

        $result = $container->call(function (?ContainerCallConcreteStub $stub = null) {
            return $stub;
        });

        $this->assertNull($result);
    }

    public function testCallWithNullableClassParameterDefaultValueWithBinding(): void
    {
        $container = new Container;
        $container->bind(ContainerCallConcreteStub::class);

        $result = $container->call(function (?ContainerCallConcreteStub $stub = null) {
            return $stub;
        });

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result);
    }

    public function testOptionalClassParametersHonorContextualBindingsOnBothCallPaths(): void
    {
        $container = new Container;
        $target = new class {
            /**
             * Return the injected dependency.
             */
            public function handle(?ContainerCallConcreteStub $service = null): ?ContainerCallConcreteStub
            {
                return $service;
            }
        };
        $container->when($target::class)->needs(ContainerCallConcreteStub::class)->give(ContainerCallContextualConcreteStub::class);

        foreach ([[$target, 'handle'], $target->handle(...)] as $callback) {
            $this->assertInstanceOf(ContainerCallContextualConcreteStub::class, $container->call($callback));
            $this->assertNull($container->call($callback, ['service' => null]));
        }
    }

    public function testMethodRecipeCacheIsPopulatedForArrayCallables(): void
    {
        $container = new Container;
        $container->call([new ContainerTestCallStub, 'inject']);

        $cache = (new ReflectionProperty(BoundMethod::class, 'methodRecipes'))->getValue();
        $key = ContainerTestCallStub::class . '::inject';

        $this->assertArrayHasKey($key, $cache);
        $this->assertCount(2, $cache[$key]);
        $this->assertInstanceOf(ParameterRecipe::class, $cache[$key][0]);
        $this->assertNull($cache[$key][0]->unresolvableMessage);
    }

    public function testMethodRecipeObjectDefaultsAreFreshAcrossCalls(): void
    {
        $container = new Container;
        $callable = [new ContainerCallObjectDefaultStub, 'handle'];

        $first = $container->call($callable);
        $second = $container->call($callable);

        $this->assertNotSame($first, $second);
    }

    public function testMethodRecipeCacheIsClearedOnFlush(): void
    {
        $container = new Container;
        $container->call([new ContainerTestCallStub, 'inject']);

        $property = new ReflectionProperty(BoundMethod::class, 'methodRecipes');
        $this->assertNotEmpty($property->getValue());

        $container->flush();

        $this->assertEmpty($property->getValue());

        // Verify it still works after flush (re-computes recipe)
        $result = $container->call([new ContainerTestCallStub, 'inject']);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testFlushStateClearsMethodAndFunctionRecipeCaches(): void
    {
        BoundMethod::flushState();

        $container = new Container;
        $container->call([new ContainerTestCallStub, 'inject']);
        $container->call('Hypervel\Tests\Container\containerTestInject');

        $methodRecipes = new ReflectionProperty(BoundMethod::class, 'methodRecipes');
        $functionRecipes = new ReflectionProperty(BoundMethod::class, 'functionRecipes');

        $this->assertNotEmpty($methodRecipes->getValue());
        $this->assertNotEmpty($functionRecipes->getValue());

        BoundMethod::flushState();

        $this->assertSame([], $methodRecipes->getValue());
        $this->assertSame([], $functionRecipes->getValue());
    }

    public function testClosuresDoNotPopulateMethodRecipeCache(): void
    {
        $container = new Container;
        $container->call(function (ContainerCallConcreteStub $stub) {
            return $stub;
        });

        $cache = (new ReflectionProperty(BoundMethod::class, 'methodRecipes'))->getValue();
        $this->assertEmpty($cache);
    }

    public function testGlobalFunctionStringsDoNotPopulateMethodRecipeCache(): void
    {
        $container = new Container;
        $container->call('Hypervel\Tests\Container\containerTestInject');

        $methodCache = (new ReflectionProperty(BoundMethod::class, 'methodRecipes'))->getValue();
        $this->assertEmpty($methodCache);

        $functionCache = (new ReflectionProperty(BoundMethod::class, 'functionRecipes'))->getValue();
        $functionName = 'Hypervel\Tests\Container\containerTestInject';
        $this->assertArrayHasKey($functionName, $functionCache);
        $this->assertCount(2, $functionCache[$functionName]);
        $this->assertInstanceOf(ParameterRecipe::class, $functionCache[$functionName][0]);
        $this->assertNull($functionCache[$functionName][0]->unresolvableMessage);
    }

    public function testFunctionRecipeObjectDefaultsAreFreshAcrossCalls(): void
    {
        $container = new Container;
        $function = 'Hypervel\Tests\Container\containerTestObjectDefault';

        $first = $container->call($function);
        $second = $container->call($function);

        $this->assertNotSame($first, $second);
    }

    public function testMethodRecipeCacheIsPopulatedForStaticMethodStrings(): void
    {
        $container = new Container;
        $result = $container->call(ContainerStaticMethodStub::class . '::inject');

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);

        $cache = (new ReflectionProperty(BoundMethod::class, 'methodRecipes'))->getValue();
        $key = ContainerStaticMethodStub::class . '::inject';
        $this->assertArrayHasKey($key, $cache);
    }

    public function testMethodRecipeCacheIsPopulatedForInvocableObjects(): void
    {
        $container = new Container;
        $result = $container->call(new ContainerCallCallableStub);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('jeffrey', $result[1]);

        $cache = (new ReflectionProperty(BoundMethod::class, 'methodRecipes'))->getValue();
        $key = ContainerCallCallableStub::class . '::__invoke';
        $this->assertArrayHasKey($key, $cache);
    }

    public function testContextualAttributeResolvesOnCachedPath(): void
    {
        $container = new Container;

        // Array callable — exercises $recipe->contextualAttribute in resolveMethodRecipeParameters
        $result = $container->call([new ContainerCallWithGiveAttributeStub, 'handle']);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result);
    }

    public function testAfterResolvingAttributeCallbacksFireOnCachedPath(): void
    {
        $container = new Container;

        $container->afterResolvingAttribute(ContainerCallTestLabel::class, function (ContainerCallTestLabel $attribute, ContainerCallTestLabelledService $service) {
            $service->label = $attribute->name;
        });

        // Array callable — exercises fireAfterResolvingAttributeCallbacks in resolveMethodRecipeParameters
        $result = $container->call([new ContainerCallWithLabelAttributeStub, 'handle']);

        $this->assertInstanceOf(ContainerCallTestLabelledService::class, $result);
        $this->assertSame('test-label', $result->label);
    }

    public function testRepeatedCallsUseSameCachedRecipes(): void
    {
        $container = new Container;

        $container->call([new ContainerTestCallStub, 'inject']);
        $property = new ReflectionProperty(BoundMethod::class, 'methodRecipes');
        $cacheAfterFirst = $property->getValue();

        $container->call([new ContainerTestCallStub, 'inject']);
        $cacheAfterSecond = $property->getValue();

        // Same array reference — no recomputation
        $key = ContainerTestCallStub::class . '::inject';
        $this->assertSame($cacheAfterFirst[$key], $cacheAfterSecond[$key]);
    }

    public function testFunctionRecipeCacheIsClearedOnFlush(): void
    {
        $container = new Container;
        $container->call('Hypervel\Tests\Container\containerTestInject');

        $property = new ReflectionProperty(BoundMethod::class, 'functionRecipes');
        $this->assertNotEmpty($property->getValue());

        $container->flush();

        $this->assertEmpty($property->getValue());

        // Verify it still works after flush (re-computes recipe)
        $result = $container->call('Hypervel\Tests\Container\containerTestInject');
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testRepeatedGlobalFunctionStringCallsUseSameCachedRecipes(): void
    {
        $container = new Container;

        $container->call('Hypervel\Tests\Container\containerTestInject');
        $property = new ReflectionProperty(BoundMethod::class, 'functionRecipes');
        $cacheAfterFirst = $property->getValue();

        $container->call('Hypervel\Tests\Container\containerTestInject');
        $cacheAfterSecond = $property->getValue();

        $key = 'Hypervel\Tests\Container\containerTestInject';
        $this->assertSame($cacheAfterFirst[$key], $cacheAfterSecond[$key]);
    }

    public function testFirstClassCallablePushesBuildStack(): void
    {
        $container = new Container;

        $container->when(ContainerCallContextualStub::class)
            ->needs(ContainerCallContextualInterface::class)
            ->give(ContainerCallContextualImplB::class);

        $stub = new ContainerCallContextualStub;
        $result = $container->call($stub->handle(...));

        $this->assertInstanceOf(ContainerCallContextualImplB::class, $result);
    }

    public function testInheritedCallablesUseTheConcreteClassContextualBindings(): void
    {
        $container = new Container;
        $container->when(ContainerCallInheritedChildStub::class)
            ->needs(ContainerCallConcreteStub::class)
            ->give(ContainerCallContextualConcreteStub::class);

        $stub = new ContainerCallInheritedChildStub;
        $container->instance(ContainerCallInheritedParentStub::class, $stub);

        foreach ([
            [$stub, '__invoke'],
            $stub,
            ContainerCallInheritedChildStub::class,
            ContainerCallInheritedParentStub::class . '@handle',
            $stub->__invoke(...),
            [$stub->__invoke(...), '__INVOKE'],
            Closure::fromCallable([$stub, '__invoke']),
            [ContainerCallInheritedChildStub::class, 'handle'],
            ContainerCallInheritedChildStub::class . '::handle',
            ContainerCallInheritedChildStub::handle(...),
        ] as $callback) {
            $this->assertInstanceOf(ContainerCallContextualConcreteStub::class, $container->call($callback));
        }

        $this->assertInstanceOf(
            ContainerCallContextualConcreteStub::class,
            $container->call(ContainerCallInheritedParentStub::class, defaultMethod: 'handle'),
        );
    }

    public function testNestedCallablesRestoreTheReturningClassContext(): void
    {
        $container = new Container;
        $outer = new class {
            /**
             * Run the nested call.
             */
            public function run(Closure $next): mixed
            {
                return $next();
            }

            /**
             * Return the contextually resolved dependency.
             */
            public function handle(ContainerCallConcreteStub $dependency): ContainerCallConcreteStub
            {
                return $dependency;
            }
        };
        $middle = new class {
            /**
             * Run the nested call.
             */
            public function run(Closure $next): mixed
            {
                return $next();
            }
        };
        $container->when($outer::class)->needs(ContainerCallConcreteStub::class)->give(ContainerCallContextualConcreteStub::class);
        $container->when($middle::class)->needs(ContainerCallConcreteStub::class)->give(ContainerCallConcreteStub::class);

        foreach ([false, true] as $firstClass) {
            $result = $container->call($firstClass ? $outer->run(...) : [$outer, 'run'], [
                'next' => fn () => $container->call($firstClass ? $middle->run(...) : [$middle, 'run'], [
                    'next' => fn () => $container->call($firstClass ? $outer->handle(...) : [$outer, 'handle']),
                ]),
            ]);

            $this->assertInstanceOf(ContainerCallContextualConcreteStub::class, $result);
            $this->assertNull($container->currentlyResolving());
        }
    }

    public function testFirstClassCallableCleansUpBuildStackAfterException(): void
    {
        $container = new Container;

        $container->when(ContainerCallFailingStub::class)
            ->needs(ContainerCallConcreteStub::class)
            ->give(ContainerCallContextualConcreteStub::class);

        try {
            $container->call((new ContainerCallFailingStub)->handle(...));

            $this->fail('Expected the callback to throw an exception.');
        } catch (RuntimeException $exception) {
            // Expected.
            $this->assertSame('Expected.', $exception->getMessage());
        }

        $this->assertNull($container->currentlyResolving());

        $dependency = $container->make(ContainerCallConcreteStub::class);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $dependency);
        $this->assertNotInstanceOf(ContainerCallContextualConcreteStub::class, $dependency);
    }

    public function testCallZeroParameterClosureUseFastPath(): void
    {
        $container = new Container;

        $result = $container->call(fn () => 'hello');

        $this->assertSame('hello', $result);
    }

    public function testParameterizedAnonymousClosureCallDoesNotCreateResolutionState(): void
    {
        $container = new ContainerCallStateInspectionStub;

        $this->assertFalse($container->hasResolutionState());

        $closure = static fn (string $value): string => $value;

        $this->assertSame('hello', $container->call($closure, ['value' => 'hello']));
        $this->assertSame('hello', $container->call([$closure, '__invoke'], ['value' => 'hello']));
        $this->assertFalse($container->hasResolutionState());
    }

    public function testCallClosureWithOptionalTypedParameterStillInjectsBoundDependency(): void
    {
        $container = new Container;
        $container->bind(ContainerCallConcreteStub::class);

        $result = $container->call(fn (?ContainerCallConcreteStub $stub = null) => $stub);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result);
    }

    public function testCallClosureWithRequiredTypedParameterStillInjectsDependency(): void
    {
        $container = new Container;

        $result = $container->call(fn (ContainerCallConcreteStub $stub) => $stub);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result);
    }

    public function testCallInvokableObjectStillWorksWithFastPath(): void
    {
        $container = new Container;

        $result = $container->call(new ContainerCallCallableStub);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('jeffrey', $result[1]);
    }
}

class ContainerTestCallStub
{
    /**
     * Return the services with the argument keys PHP received.
     *
     * @return array<array-key, ContainerCallConcreteStub>
     */
    public function services(#[ContainerCallTestLabel('service')] ContainerCallConcreteStub ...$services): array
    {
        return $services;
    }

    public function work()
    {
        return func_get_args();
    }

    public function inject(ContainerCallConcreteStub $stub, $default = 'taylor')
    {
        return func_get_args();
    }

    public function unresolvable($foo, $bar)
    {
        return func_get_args();
    }
}

class ContainerCallTypedScalarStub
{
    /**
     * Create a new stub instance.
     */
    public function __construct(
        public int $timeout,
    ) {
    }
}

class ContainerCallConcreteStub
{
}

class ContainerCallContextualConcreteStub extends ContainerCallConcreteStub
{
}

class ContainerCallFailingStub
{
    /**
     * Throw after the container resolves the contextual dependency.
     */
    public function handle(ContainerCallConcreteStub $stub): never
    {
        throw new RuntimeException('Expected.');
    }
}

function containerTestInject(ContainerCallConcreteStub $stub, $default = 'taylor')
{
    return func_get_args();
}

function containerTestObjectDefault(stdClass $default = new stdClass): stdClass
{
    return $default;
}

class ContainerCallObjectDefaultStub
{
    public function handle(stdClass $default = new stdClass): stdClass
    {
        return $default;
    }
}

class ContainerMagicCallStub
{
    /**
     * Declare a dependency invisible to external callers.
     */
    private function hidden(ContainerCallConcreteStub $service): void
    {
    }

    /**
     * Return the arguments received by the magic method.
     */
    public function __call(string $method, array $arguments): array
    {
        return [$method, ...$arguments];
    }

    /**
     * Return the arguments received by the magic static method.
     */
    public static function __callStatic(string $method, array $arguments): array
    {
        return [$method, ...$arguments];
    }
}

class ContainerStaticMethodStub
{
    public static function inject(ContainerCallConcreteStub $stub, $default = 'taylor')
    {
        return func_get_args();
    }
}

class ContainerCallCallableStub
{
    public function __invoke(ContainerCallConcreteStub $stub, $default = 'jeffrey')
    {
        return func_get_args();
    }
}

class ContainerCallCallableClassStringStub
{
    public $stub;

    public $default;

    public function __construct(ContainerCallConcreteStub $stub, $default = 'jeffrey')
    {
        $this->stub = $stub;
        $this->default = $default;
    }

    public function __invoke(ContainerTestCallStub $dependency)
    {
        return [$this->stub, $this->default, $dependency];
    }
}

class ContainerCallStateInspectionStub extends Container
{
    public function hasResolutionState(): bool
    {
        return $this->getResolutionState() !== null;
    }
}

class ContainerCallWithGiveAttributeStub
{
    public function handle(#[Give(ContainerCallConcreteStub::class)] mixed $dependency): mixed
    {
        return $dependency;
    }
}

class ContainerCallWithLabelAttributeStub
{
    public function handle(#[ContainerCallTestLabel('test-label')] ContainerCallTestLabelledService $service): ContainerCallTestLabelledService
    {
        return $service;
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
class ContainerCallTestLabel
{
    public function __construct(
        public readonly string $name,
    ) {
    }
}

class ContainerCallTestLabelledService
{
    public ?string $label = null;
}

interface ContainerCallContextualInterface
{
}

class ContainerCallContextualImplB implements ContainerCallContextualInterface
{
}

class ContainerCallContextualStub
{
    public function handle(ContainerCallContextualInterface $dependency): ContainerCallContextualInterface
    {
        return $dependency;
    }
}

class ContainerCallInheritedParentStub
{
    public function __invoke(ContainerCallConcreteStub $dependency): ContainerCallConcreteStub
    {
        return $dependency;
    }

    public static function handle(ContainerCallConcreteStub $dependency): ContainerCallConcreteStub
    {
        return $dependency;
    }
}

class ContainerCallInheritedChildStub extends ContainerCallInheritedParentStub
{
}
