<?php

declare(strict_types=1);

namespace Hypervel\Tests\Container;

use Hypervel\Container\Attributes\Bind;
use Hypervel\Container\Attributes\Singleton;
use Hypervel\Container\Container;
use Hypervel\Container\ContainerResolutionState;
use Hypervel\Container\SharedResolution;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Container\CircularDependencyException;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Throwable;

use function array_map;
use function array_sum;
use function Hypervel\Coroutine\parallel;
use function microtime;
use function spl_object_id;
use function usleep;

class CoroutineSafetyTest extends TestCase
{
    public function testResolutionStateIsReplicatedWhenContextIsForked(): void
    {
        $container = new CoroutineResolutionStateInspectionContainer;
        $parent = $container->resolutionState();
        $parent->depth = 2;
        $parent->buildStack = ['parent-build'];
        $parent->resolvingStack = ['parent-resolution'];
        $parent->parameterOverrides = [['value' => 'parent']];
        $result = new Channel(1);

        $childId = Coroutine::fork(static function () use ($container, $result): void {
            $child = $container->resolutionState();
            $before = [
                'depth' => $child->depth,
                'build' => $child->buildStack,
                'resolving' => $child->resolvingStack,
                'overrides' => $child->parameterOverrides,
            ];

            ++$child->depth;
            $child->buildStack[] = 'child-build';
            $child->resolvingStack[] = 'child-resolution';
            $child->parameterOverrides[] = ['value' => 'child'];

            $result->push([
                'id' => spl_object_id($child),
                'before' => $before,
                'after' => [
                    'depth' => $child->depth,
                    'build' => $child->buildStack,
                    'resolving' => $child->resolvingStack,
                    'overrides' => $child->parameterOverrides,
                ],
            ]);
        });

        $child = $result->pop(1.0);
        Coroutine::join([$childId], 1.0);

        $this->assertNotSame(spl_object_id($parent), $child['id']);
        $this->assertSame([
            'depth' => 2,
            'build' => ['parent-build'],
            'resolving' => ['parent-resolution'],
            'overrides' => [['value' => 'parent']],
        ], $child['before']);
        $this->assertSame([
            'depth' => 3,
            'build' => ['parent-build', 'child-build'],
            'resolving' => ['parent-resolution', 'child-resolution'],
            'overrides' => [['value' => 'parent'], ['value' => 'child']],
        ], $child['after']);
        $this->assertSame(2, $parent->depth);
        $this->assertSame(['parent-build'], $parent->buildStack);
        $this->assertSame(['parent-resolution'], $parent->resolvingStack);
        $this->assertSame([['value' => 'parent']], $parent->parameterOverrides);
    }

    public function testScopedInstancesAreIsolatedPerCoroutine(): void
    {
        $container = new Container;
        $container->scoped(CoroutineCounter::class);

        $results = parallel([
            'co1' => function () use ($container) {
                $counter = $container->make(CoroutineCounter::class);
                $counter->increment();
                usleep(100);

                return $counter->getValue();
            },
            'co2' => function () use ($container) {
                $counter = $container->make(CoroutineCounter::class);
                $counter->increment();
                $counter->increment();

                return $counter->getValue();
            },
        ]);

        $this->assertSame(1, $results['co1']);
        $this->assertSame(2, $results['co2']);
    }

    public function testScopedInstanceReturnsSameInstanceWithinCoroutine(): void
    {
        $container = new Container;
        $container->scoped(CoroutineCounter::class);

        $results = parallel([
            'co1' => function () use ($container) {
                $first = $container->make(CoroutineCounter::class);
                $second = $container->make(CoroutineCounter::class);

                return $first === $second;
            },
        ]);

        $this->assertTrue($results['co1']);
    }

    public function testForkedCoroutineInheritsScopedInstances(): void
    {
        $container = new Container;
        $container->scoped(CoroutineCounter::class);
        $instance = $container->make(CoroutineCounter::class);
        $result = new Channel(1);

        $childId = Coroutine::fork(static function () use ($container, $result): void {
            $result->push($container->make(CoroutineCounter::class));
        });

        $this->assertSame($instance, $result->pop(1.0));
        Coroutine::join([$childId], 1.0);
    }

    public function testForkCannotResolveAScopedInstanceUntilAllEnclosingSharedBuildsFinish(): void
    {
        $container = new Container;
        $container->scoped(CoroutineCounter::class);
        $instance = $container->make(CoroutineCounter::class);
        $finished = new Channel(1);
        $results = new Channel(2);

        $resolve = static function () use ($container): CoroutineCounter|BindingResolutionException {
            try {
                return $container->make(CoroutineCounter::class);
            } catch (BindingResolutionException $exception) {
                return $exception;
            }
        };

        $container->singleton('inner', static fn (): int => Coroutine::fork(static function () use ($finished, $results, $resolve): void {
            $results->push($resolve());
            $finished->pop(1);
            $results->push($resolve());
            $finished->pop(1);
            $results->push($resolve());
        }));

        $container->singleton('outer', static function () use ($container, $finished, $results): array {
            $child = $container->make('inner');
            $finished->push(true);

            return [$child, $results->pop(1), $results->pop(1)];
        });

        [$child, $inner, $outer] = $container->make('outer');
        $finished->push(true);
        Coroutine::join([$child], 1);

        $this->assertInstanceOf(BindingResolutionException::class, $inner);
        $this->assertStringContainsString('[inner]', $inner->getMessage());
        $this->assertInstanceOf(BindingResolutionException::class, $outer);
        $this->assertStringContainsString('[outer]', $outer->getMessage());
        $this->assertSame($instance, $results->pop(1));
    }

    public function testScopedInstanceIsKeptWhenASharedInstanceIsSetOverItsBinding(): void
    {
        $container = new Container;
        $container->scoped(CoroutineCounter::class);
        $shared = new CoroutineCounter;
        $replaced = new Channel(1);

        [[$first, $second]] = parallel([
            function () use ($container, $replaced): array {
                $own = $container->make(CoroutineCounter::class);
                $replaced->pop(1.0);

                return [$own, $container->make(CoroutineCounter::class)];
            },
            function () use ($container, $shared, $replaced): void {
                $container->instance(CoroutineCounter::class, $shared);
                $container->make(CoroutineCounter::class);
                $replaced->push(true);
            },
        ]);

        $this->assertSame($first, $second);
        $this->assertNotSame($shared, $second);
    }

    public function testForgetScopedInstancesCleansUpForNextRequest(): void
    {
        $container = new Container;
        $container->scoped(CoroutineRequestState::class);

        $results = parallel([
            'result' => function () use ($container) {
                $state = $container->make(CoroutineRequestState::class);
                $state->value = 'request-1';
                $beforeCleanup = $state->value;

                $container->forgetScopedInstances();

                $state2 = $container->make(CoroutineRequestState::class);
                $afterCleanup = $state2->value;

                return ['before' => $beforeCleanup, 'after' => $afterCleanup];
            },
        ]);

        $this->assertSame('request-1', $results['result']['before']);
        $this->assertNull($results['result']['after']);
    }

    public function testForgetScopedInstancesInOneCoroutineDoesNotAffectAnother(): void
    {
        $container = new Container;
        $container->scoped(CoroutineRequestState::class);

        $results = parallel([
            'co1' => function () use ($container) {
                $state = $container->make(CoroutineRequestState::class);
                $state->value = 'co1-data';
                usleep(200);

                // After co2 has already cleaned up, co1's data should still be there
                return $container->make(CoroutineRequestState::class)->value;
            },
            'co2' => function () use ($container) {
                $state = $container->make(CoroutineRequestState::class);
                $state->value = 'co2-data';
                $container->forgetScopedInstances();
                usleep(50);

                return $container->make(CoroutineRequestState::class)->value;
            },
        ]);

        $this->assertSame('co1-data', $results['co1']);
        $this->assertNull($results['co2']);
    }

    public function testBuildStackIsIsolatedPerCoroutine(): void
    {
        $container = new Container;

        $container->bind(CoroutineSlowService::class, function ($container) {
            usleep(100);

            return new CoroutineSlowService;
        });

        $container->when(CoroutineConsumerA::class)
            ->needs(CoroutineDependencyInterface::class)
            ->give(CoroutineImplementationA::class);

        $container->when(CoroutineConsumerB::class)
            ->needs(CoroutineDependencyInterface::class)
            ->give(CoroutineImplementationB::class);

        $results = parallel([
            'co1' => function () use ($container) {
                $consumer = $container->make(CoroutineConsumerA::class);

                return $consumer->dependency::class;
            },
            'co2' => function () use ($container) {
                $consumer = $container->make(CoroutineConsumerB::class);

                return $consumer->dependency::class;
            },
        ]);

        $this->assertSame(CoroutineImplementationA::class, $results['co1']);
        $this->assertSame(CoroutineImplementationB::class, $results['co2']);
    }

    public function testParameterOverridesAreIsolatedPerCoroutine(): void
    {
        $container = new Container;

        // Bind CoroutineSlowDependency with a factory that yields.
        // CoroutineConfigurableService takes (CoroutineSlowDependency, string $config).
        // The slow dependency is resolved FIRST, yielding before the $config
        // parameter override is read from Context. If the override stack were
        // shared, co2's overrides would corrupt co1's $config lookup.
        $container->bind(CoroutineSlowDependency::class, function () {
            usleep(100);

            return new CoroutineSlowDependency;
        });

        $container->bind(CoroutineConfigurableService::class);

        $results = parallel([
            'co1' => function () use ($container) {
                $service = $container->make(CoroutineConfigurableService::class, ['config' => 'value-a']);

                return $service->config;
            },
            'co2' => function () use ($container) {
                $service = $container->make(CoroutineConfigurableService::class, ['config' => 'value-b']);

                return $service->config;
            },
        ]);

        $this->assertSame('value-a', $results['co1']);
        $this->assertSame('value-b', $results['co2']);
    }

    public function testYieldingFactoryClosureDoesNotCorruptOtherCoroutines(): void
    {
        $container = new Container;

        $container->bind(CoroutineSlowService::class, function ($container) {
            $dep = $container->make(CoroutineFastDependency::class);
            usleep(100);

            return new CoroutineSlowService($dep);
        });

        $container->bind(CoroutineFastService::class, function ($container) {
            return new CoroutineFastService($container->make(CoroutineFastDependency::class));
        });

        $results = parallel([
            'slow' => function () use ($container) {
                return $container->make(CoroutineSlowService::class);
            },
            'fast' => function () use ($container) {
                return $container->make(CoroutineFastService::class);
            },
        ]);

        $this->assertInstanceOf(CoroutineSlowService::class, $results['slow']);
        $this->assertInstanceOf(CoroutineFastService::class, $results['fast']);
    }

    public function testExceptionDuringResolutionDoesNotCorruptParameterOverrideStack(): void
    {
        $container = new Container;

        $container->bind('failing-service', function () {
            throw new RuntimeException('Service creation failed');
        });

        try {
            $container->make('failing-service', ['param' => 'value']);
        } catch (RuntimeException) {
            // Expected
        }

        // The parameter override stack should be clean — subsequent resolution should work
        $container->bind('working-service', function ($app, $params) {
            return $params;
        });

        $result = $container->make('working-service');
        $this->assertSame([], $result);
    }

    public function testExceptionDuringBuildDoesNotCorruptBuildStack(): void
    {
        $container = new Container;

        try {
            $container->make(CoroutineUnresolvableDependencyStub::class);
        } catch (BindingResolutionException) {
            // Expected
        }

        // BuildStack should be clean — subsequent resolution should not show
        // the failed class in build stack error messages
        try {
            $container->make(CoroutineDependencyInterface::class);
        } catch (BindingResolutionException $e) {
            $this->assertStringNotContainsString(
                CoroutineUnresolvableDependencyStub::class,
                $e->getMessage()
            );
            $this->assertSame(
                'Target [Hypervel\Tests\Container\CoroutineDependencyInterface] is not instantiable.',
                $e->getMessage()
            );
        }
    }

    #[DataProvider('explicitSingletonWaiterProvider')]
    public function testConcurrentResolutionWaitsForExplicitSingletonCallbacks(bool $useTransientResolution): void
    {
        $container = new CoroutineInspectingContainer;
        $callbackEntered = new Channel(1);
        $releaseCallback = new Channel(1);
        $waiterEntered = new Channel(1);
        $container->waiterEntered = $waiterEntered;
        $constructions = 0;

        $container->singleton('service', function () use (&$constructions) {
            $service = new stdClass;
            $service->status = 'constructed';
            ++$constructions;

            return $service;
        });
        $container->resolving('service', function ($service) use ($callbackEntered, $container, $releaseCallback): void {
            // The owner may look its unfinished service up; another coroutine still has to wait for it.
            $container->make('service');
            $callbackEntered->push(true);
            $releaseCallback->pop();
            $service->status = 'ready';
        });

        $results = parallel([
            'owner' => fn () => $container->make('service'),
            'waiter' => function () use ($callbackEntered, $container, $useTransientResolution) {
                $callbackEntered->pop();

                return $useTransientResolution
                    ? $container->makeTransient('service')
                    : $container->make('service');
            },
            'release' => function () use ($waiterEntered, $releaseCallback): bool {
                $waiterObserved = $waiterEntered->pop(1);
                $releaseCallback->push(true);

                return $waiterObserved;
            },
        ]);

        $this->assertTrue($results['release']);
        $this->assertSame(1, $constructions);
        $this->assertSame($results['owner'], $results['waiter']);
        $this->assertSame('ready', $results['owner']->status);
    }

    public static function explicitSingletonWaiterProvider(): array
    {
        return [
            'ordinary resolution' => [false],
            'transient resolution' => [true],
        ];
    }

    public function testCloningDuringSingletonResolutionDoesNotInheritTheUnfinishedService(): void
    {
        $container = new Container;
        $clone = null;
        $container->singleton('service', static fn () => new stdClass);
        $container->afterResolving('service', static function (stdClass $service, Container $container) use (&$clone) {
            $clone ??= clone $container;
        });

        $original = $container->make('service');

        $this->assertFalse($clone->resolved('service'));
        [$fresh] = parallel([static fn () => $clone->make('service')]);
        $this->assertNotSame($original, $fresh);
        $this->assertSame($fresh, $clone->make('service'));
    }

    #[TestWith([CoroutineBoundService::class], 'binding matches')]
    #[TestWith([CoroutineDefaultService::class], 'binding misses')]
    public function testOverlappingBindingChecksShareTheWinningBuild(string $abstract): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(static function (array $environments): bool {
            usleep(5000);

            return $environments === ['production'];
        });
        $container->resolving(CoroutineBoundService::class, static function (): void {
            usleep(5000);
        });

        $resolve = static fn () => $container->make($abstract);
        [$first, $second] = parallel([$resolve, $resolve]);

        $this->assertSame($first, $second);
        $this->assertSame($first, $container->make($abstract));
    }

    public function testAnInstanceRegisteredDuringBindingDiscoverySurvivesParameterizedBuilds(): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(static function (): bool {
            usleep(5000);

            return true;
        });

        $instance = new CoroutineAlternateService;
        [$resolved] = parallel([
            static fn () => $container->make(CoroutineBoundService::class),
            static fn () => $container->instance(CoroutineBoundService::class, $instance),
        ]);

        $this->assertSame($instance, $resolved);
        $built = $container->makeWith(CoroutineBoundService::class, ['name' => 'custom']);
        $this->assertSame('custom', $built->name);
        $this->assertSame($instance, $container->make(CoroutineBoundService::class));
    }

    public function testConcurrentAutoSingletonConstructionConverges(): void
    {
        $container = new CoroutineInspectingContainer;
        $dependencyEntered = new Channel(1);
        $releaseDependency = new Channel(2);
        $waiterEntered = new Channel(1);
        $container->waiterEntered = $waiterEntered;

        $container->bind(CoroutineCoordinatedDependency::class, function () use ($dependencyEntered, $releaseDependency) {
            $dependencyEntered->push(true);
            $releaseDependency->pop();

            return new CoroutineCoordinatedDependency;
        });
        CoroutineCoordinatedService::$constructions = 0;

        try {
            $results = parallel([
                'owner' => fn () => $container->make(CoroutineCoordinatedService::class),
                'waiter' => function () use ($dependencyEntered, $container) {
                    $dependencyEntered->pop();

                    return $container->make(CoroutineCoordinatedService::class);
                },
                'release' => function () use ($waiterEntered, $releaseDependency): bool {
                    $waiterObserved = $waiterEntered->pop(1);
                    $releaseDependency->push(true);
                    $releaseDependency->push(true);

                    return $waiterObserved;
                },
            ]);
            $constructions = CoroutineCoordinatedService::$constructions;
        } finally {
            CoroutineCoordinatedService::$constructions = 0;
        }

        $this->assertTrue($results['release']);
        $this->assertSame(1, $constructions);
        $this->assertSame($results['owner'], $results['waiter']);
    }

    public function testConcurrentTransientResolutionDoesNotJoinImplicitSharedResolution(): void
    {
        $container = new Container;
        $normalDependencyEntered = new Channel(1);
        $transientDependencyEntered = new Channel(1);
        $releaseDependency = new Channel(2);
        $constructions = 0;
        CoroutineCoordinatedService::$constructions = 0;

        $container->bind(
            CoroutineCoordinatedDependency::class,
            function () use (
                &$constructions,
                $normalDependencyEntered,
                $transientDependencyEntered,
                $releaseDependency,
            ): CoroutineCoordinatedDependency {
                ++$constructions;

                ($constructions === 1 ? $normalDependencyEntered : $transientDependencyEntered)->push(true);
                $releaseDependency->pop();

                return new CoroutineCoordinatedDependency;
            },
        );

        try {
            $results = parallel([
                'normal' => fn () => $container->make(CoroutineCoordinatedService::class),
                'transient' => function () use ($container, $normalDependencyEntered) {
                    $normalDependencyEntered->pop();

                    return $container->makeTransient(CoroutineCoordinatedService::class);
                },
                'release' => function () use ($transientDependencyEntered, $releaseDependency): bool {
                    $transientConstructionEntered = $transientDependencyEntered->pop(1);
                    $releaseDependency->push(true);
                    $releaseDependency->push(true);

                    return $transientConstructionEntered === true;
                },
            ]);
            $serviceConstructions = CoroutineCoordinatedService::$constructions;
        } finally {
            CoroutineCoordinatedService::$constructions = 0;
        }

        $this->assertTrue($results['release']);
        $this->assertSame(2, $serviceConstructions);
        $this->assertNotSame($results['normal'], $results['transient']);
        $this->assertSame($results['normal'], $container->make(CoroutineCoordinatedService::class));
    }

    public function testTransientBindingDoesNotAdoptAnInFlightDirectResolution(): void
    {
        $container = new Container;
        $dependencyEntered = new Channel(2);
        $releaseDependency = new Channel(3);

        $container->bind(
            CoroutineImplicitLifetimeContract::class,
            CoroutineImplicitLifetimeConcrete::class,
        );
        $container->bind(
            CoroutineImplicitLifetimeDependency::class,
            function () use ($dependencyEntered, $releaseDependency): CoroutineImplicitLifetimeDependency {
                $dependencyEntered->push(true);
                $releaseDependency->pop(1);

                return new CoroutineImplicitLifetimeDependency;
            },
        );

        $results = parallel([
            'direct' => fn () => $container->make(CoroutineImplicitLifetimeConcrete::class),
            'bound' => function () use ($container, $dependencyEntered) {
                $dependencyEntered->pop(1);

                return $container->make(CoroutineImplicitLifetimeContract::class);
            },
            'release' => function () use ($dependencyEntered, $releaseDependency): bool {
                $bothConstructionsEntered = $dependencyEntered->pop(1);
                $releaseDependency->push(true);
                $releaseDependency->push(true);

                return $bothConstructionsEntered === true;
            },
        ]);

        $this->assertTrue($results['release']);
        $this->assertNotSame($results['direct'], $results['bound']);

        $releaseDependency->push(true);

        $this->assertNotSame(
            $results['bound'],
            $container->make(CoroutineImplicitLifetimeContract::class),
        );
    }

    public function testConcurrentTransientConstructionDoesNotCoordinateOrShare(): void
    {
        $container = new Container;
        $dependencyEntered = new Channel(2);
        $releaseDependency = new Channel(2);

        $container->bind(CoroutineCoordinatedDependency::class, function () use ($dependencyEntered, $releaseDependency) {
            $dependencyEntered->push(true);
            $releaseDependency->pop();

            return new CoroutineCoordinatedDependency;
        });
        CoroutineTransientService::$constructions = 0;

        try {
            $results = parallel([
                'first' => fn () => $container->make(CoroutineTransientService::class),
                'second' => fn () => $container->make(CoroutineTransientService::class),
                'release' => function () use ($dependencyEntered, $releaseDependency): bool {
                    $firstEntered = $dependencyEntered->pop(1);
                    $secondEntered = $dependencyEntered->pop(1);
                    $releaseDependency->push(true);
                    $releaseDependency->push(true);

                    return $firstEntered === true && $secondEntered === true;
                },
            ]);
            $constructions = CoroutineTransientService::$constructions;
        } finally {
            CoroutineTransientService::$constructions = 0;
        }

        $this->assertTrue($results['release']);
        $this->assertSame(2, $constructions);
        $this->assertNotSame($results['first'], $results['second']);
    }

    public function testConcurrentFailureFansOutAndAllowsRetry(): void
    {
        $container = new CoroutineInspectingContainer;
        $callbackEntered = new Channel(1);
        $releaseCallback = new Channel(1);
        $waiterEntered = new Channel(1);
        $container->waiterEntered = $waiterEntered;
        $constructions = 0;
        $shouldFail = true;

        $container->singleton('service', function () use (&$constructions) {
            $service = new stdClass;
            $service->construction = ++$constructions;

            return $service;
        });
        $container->resolving('service', function () use (&$shouldFail, $callbackEntered, $releaseCallback): void {
            if (! $shouldFail) {
                return;
            }

            $callbackEntered->push(true);
            $releaseCallback->pop();

            throw new RuntimeException('callback failed');
        });

        $results = parallel([
            'owner' => function () use ($container) {
                try {
                    return $container->make('service');
                } catch (RuntimeException $exception) {
                    return $exception;
                }
            },
            'waiter' => function () use ($callbackEntered, $container) {
                $callbackEntered->pop();

                try {
                    return $container->make('service');
                } catch (RuntimeException $exception) {
                    return $exception;
                }
            },
            'release' => function () use ($waiterEntered, $releaseCallback): bool {
                $waiterObserved = $waiterEntered->pop(1);
                $releaseCallback->push(true);

                return $waiterObserved;
            },
        ]);

        $this->assertTrue($results['release']);
        $this->assertInstanceOf(RuntimeException::class, $results['owner']);
        $this->assertSame($results['owner'], $results['waiter']);
        $this->assertSame(1, $constructions);

        $shouldFail = false;
        $retried = $container->make('service');

        $this->assertSame(2, $retried->construction);
        $this->assertSame($retried, $container->make('service'));
    }

    public function testDescendantCannotWaitOnAncestorOwnedResolution(): void
    {
        $container = new Container;
        $descendantResult = new Channel(1);

        $container->singleton('service', function () use ($container, $descendantResult) {
            $childId = SwooleCoroutine::create(function () use ($container, $descendantResult): void {
                try {
                    $container->make('service');
                } catch (CanceledException) {
                    return;
                } catch (Throwable $exception) {
                    $descendantResult->push($exception);
                }
            });

            try {
                $exception = $descendantResult->pop(1);

                if ($exception === false) {
                    $this->fail('The descendant remained blocked on its ancestor-owned resolution.');
                }

                $this->assertInstanceOf(CircularDependencyException::class, $exception);
            } finally {
                if (SwooleCoroutine::exists($childId)) {
                    SwooleCoroutine::cancel($childId, true);
                }
            }

            return new stdClass;
        });

        $this->assertInstanceOf(stdClass::class, $container->make('service'));
    }

    #[TestWith([false], 'one container')]
    #[TestWith([true], 'two containers')]
    public function testCoordinatorWaitCycleIsRejected(bool $separateContainers): void
    {
        $firstContainer = new Container;
        $secondContainer = $separateContainers ? new Container : $firstContainer;
        $firstEntered = new Channel(1);
        $secondEntered = new Channel(1);
        $resultChannel = new Channel(2);

        $firstContainer->singleton('first', function () use ($secondContainer, $firstEntered, $secondEntered) {
            $firstEntered->push(true);
            $secondEntered->pop();

            return $secondContainer->make('second');
        });
        $secondContainer->singleton('second', function () use ($firstContainer, $firstEntered, $secondEntered) {
            $secondEntered->push(true);
            $firstEntered->pop();

            return $firstContainer->make('first');
        });

        $firstId = SwooleCoroutine::create(
            function () use ($firstContainer, $resultChannel): void {
                try {
                    $result = $firstContainer->make('first');
                } catch (CanceledException) {
                    return;
                } catch (Throwable $exception) {
                    $result = $exception;
                }

                $resultChannel->push(['first', $result]);
            },
        );
        $secondId = SwooleCoroutine::create(
            function () use ($secondContainer, $resultChannel): void {
                try {
                    $result = $secondContainer->make('second');
                } catch (CanceledException) {
                    return;
                } catch (Throwable $exception) {
                    $result = $exception;
                }

                $resultChannel->push(['second', $result]);
            },
        );

        try {
            $firstResult = $resultChannel->pop(1);
            $secondResult = $resultChannel->pop(1);
        } finally {
            foreach ([$firstId, $secondId] as $childId) {
                if (SwooleCoroutine::exists($childId)) {
                    SwooleCoroutine::cancel($childId, true);
                }
            }
        }

        $this->assertIsArray($firstResult, 'The first coordinator result timed out.');
        $this->assertIsArray($secondResult, 'The second coordinator result timed out.');

        $results = [
            $firstResult[0] => $firstResult[1],
            $secondResult[0] => $secondResult[1],
        ];

        $this->assertInstanceOf(CircularDependencyException::class, $results['first']);
        $this->assertSame($results['first'], $results['second']);
    }

    #[TestWith([true], 'child waits first')]
    #[TestWith([false], 'other owner waits first')]
    public function testResolutionCycleThroughAChildIsRejectedInEitherOrder(bool $childFirst): void
    {
        $container = new Container;
        $startChild = new Channel(1);
        $startPeer = new Channel(1);

        $container->singleton('parent', static function () use ($container, $startChild) {
            $finished = new Channel(1);
            $child = Coroutine::create(static function () use ($container, $startChild, $finished): void {
                $startChild->pop();
                try {
                    $result = $container->make('peer');
                } catch (Throwable $exception) {
                    $result = $exception;
                }
                $finished->push($result);
            });

            $result = $finished->pop(2);
            if ($result === false) {
                SwooleCoroutine::cancel($child, true);
                self::fail('The child remained blocked during shared resolution.');
            }
            if ($result instanceof Throwable) {
                throw $result;
            }
            return $result;
        });
        $container->singleton('peer', static function () use ($container, $startPeer) {
            $startPeer->pop();
            return $container->make('parent');
        });

        $resolve = static function (string $service) use ($container) {
            try {
                return $container->make($service);
            } catch (CircularDependencyException $exception) {
                return $exception;
            }
        };

        [$parent, $peer] = parallel([
            fn () => $resolve('parent'),
            fn () => $resolve('peer'),
            static function () use ($childFirst, $startChild, $startPeer): void {
                foreach ($childFirst ? [$startChild, $startPeer] : [$startPeer, $startChild] as $gate) {
                    $gate->push(true);
                }
            },
        ]);

        $this->assertInstanceOf(CircularDependencyException::class, $parent);
        $this->assertSame($parent, $peer);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanceledWaiterRemovesCoordinatorEdge(bool $throwException): void
    {
        $container = new CoroutineInspectingContainer;
        $ownerEntered = new Channel(1);
        $releaseOwner = new Channel(1);
        $ownerFinished = new Channel(1);
        $waiterFinished = new Channel(1);

        $container->singleton('service', function () use ($ownerEntered, $releaseOwner) {
            $ownerEntered->push(true);
            $releaseOwner->pop();

            return new stdClass;
        });

        $ownerId = SwooleCoroutine::create(function () use ($container, $ownerFinished): void {
            $ownerFinished->push($container->make('service'));
        });
        $ownerEntered->pop();

        $waiterId = SwooleCoroutine::create(function () use ($container, $waiterFinished): void {
            try {
                $container->make('service');
            } catch (CanceledException $exception) {
                $waiterFinished->push($exception);
            }
        });

        try {
            $deadline = microtime(true) + 1;

            while ($container->waitCount() !== 1 && microtime(true) < $deadline) {
                usleep(100);
            }

            $this->assertSame(1, $container->waitCount());
            $this->assertTrue(SwooleCoroutine::cancel($waiterId, $throwException));
            $this->assertInstanceOf(CanceledException::class, $waiterFinished->pop(1));
            $this->assertSame(0, $container->waitCount());
        } finally {
            $releaseOwner->push(true, 0.001);
            $this->cancelSurvivingCoroutines([$ownerId, $waiterId]);
        }

        $this->assertInstanceOf(stdClass::class, $ownerFinished->pop(1));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOwnerCancellationReachesOnlyTheOwnerAndTheNextResolutionRetries(bool $cleanupThrows): void
    {
        $container = new CoroutineInspectingContainer;
        $ownerEntered = new Channel(1);
        $releaseOwner = new Channel(1);
        $ownerFinished = new Channel(1);
        $waiterFinished = new Channel(1);
        $attempts = 0;

        $cleanupException = new RuntimeException('Resolution cleanup failed.');
        $container->singleton('service', function () use ($ownerEntered, $releaseOwner, &$attempts, $cleanupThrows, $cleanupException) {
            if (++$attempts === 1) {
                $ownerEntered->push(true);
                try {
                    $releaseOwner->pop();
                } finally {
                    if ($cleanupThrows) {
                        usleep(1000);

                        throw $cleanupException;
                    }
                }
            }

            return new stdClass;
        });

        $ownerId = SwooleCoroutine::create(function () use ($container, $ownerFinished): void {
            try {
                $container->make('service');
            } catch (Throwable $exception) {
                $ownerFinished->push($exception);
            }
        });
        $ownerEntered->pop();

        $waiterId = SwooleCoroutine::create(function () use ($container, $waiterFinished): void {
            try {
                $container->make('service');
            } catch (Throwable $exception) {
                $waiterFinished->push($exception);
            }
        });

        try {
            $deadline = microtime(true) + 1;

            while ($container->waitCount() !== 1 && microtime(true) < $deadline) {
                usleep(100);
            }

            $this->assertSame(1, $container->waitCount());
            $this->assertTrue(SwooleCoroutine::cancel($ownerId, true));

            $ownerException = $ownerFinished->pop(1);
            $waiterException = $waiterFinished->pop(1);
            SwooleCoroutine::join([$ownerId, $waiterId], 1);
            $this->assertFalse(SwooleCoroutine::exists($ownerId));
            $this->assertFalse(SwooleCoroutine::exists($waiterId));

            if ($cleanupThrows) {
                $this->assertSame($cleanupException, $ownerException);
                $this->assertInstanceOf(CanceledException::class, $ownerException->getPrevious());
            } else {
                $this->assertInstanceOf(CanceledException::class, $ownerException);
            }

            $this->assertTrue(Coroutine::causedByCancellation($ownerException));
            $this->assertInstanceOf(BindingResolutionException::class, $waiterException);
            $this->assertInstanceOf(ForeignCancellationException::class, $waiterException->getPrevious());
            $this->assertSame($ownerException, $waiterException->getPrevious()->getPrevious());
            $this->assertFalse(Coroutine::causedByCancellation($waiterException));
        } finally {
            $releaseOwner->push(true, 0.001);
            $this->cancelSurvivingCoroutines([$ownerId, $waiterId]);
        }

        $this->assertInstanceOf(stdClass::class, $container->make('service'));
        $this->assertSame(2, $attempts);
    }

    /**
     * Cancel and join the given child coroutines that are still running.
     *
     * @param list<int> $coroutineIds
     */
    protected function cancelSurvivingCoroutines(array $coroutineIds): void
    {
        foreach ($coroutineIds as $coroutineId) {
            if (SwooleCoroutine::exists($coroutineId)) {
                SwooleCoroutine::cancel($coroutineId, true);
                SwooleCoroutine::join([$coroutineId], 1);
            }
        }
    }
}

class CoroutineResolutionStateInspectionContainer extends Container
{
    public function resolutionState(): ContainerResolutionState
    {
        return $this->getOrCreateResolutionState();
    }
}

// --- Stub classes for coroutine safety tests ---

class CoroutineCounter
{
    private int $count = 0;

    public function increment(): void
    {
        ++$this->count;
    }

    public function getValue(): int
    {
        return $this->count;
    }
}

class CoroutineRequestState
{
    public ?string $value = null;
}

interface CoroutineDependencyInterface
{
}

class CoroutineImplementationA implements CoroutineDependencyInterface
{
}

class CoroutineImplementationB implements CoroutineDependencyInterface
{
}

class CoroutineConsumerA
{
    public function __construct(
        public readonly CoroutineSlowService $slowService,
        public readonly CoroutineDependencyInterface $dependency,
    ) {
    }
}

class CoroutineConsumerB
{
    public function __construct(
        public readonly CoroutineSlowService $slowService,
        public readonly CoroutineDependencyInterface $dependency,
    ) {
    }
}

class CoroutineSlowDependency
{
}

class CoroutineConfigurableService
{
    public function __construct(
        public readonly CoroutineSlowDependency $slowDependency,
        public readonly string $config,
    ) {
    }
}

class CoroutineFastDependency
{
}

class CoroutineSlowService
{
    public function __construct(
        public readonly ?CoroutineFastDependency $dependency = null,
    ) {
    }
}

class CoroutineFastService
{
    public function __construct(
        public readonly CoroutineFastDependency $dependency,
    ) {
    }
}

class CoroutineUnresolvableDependencyStub
{
    public function __construct(string $unresolvable)
    {
    }
}

class CoroutineInspectingContainer extends Container
{
    public ?Channel $waiterEntered = null;

    protected function awaitSharedResolution(string $abstract, SharedResolution $resolution): mixed
    {
        $this->waiterEntered?->push(true);

        return parent::awaitSharedResolution($abstract, $resolution);
    }

    public function waitCount(): int
    {
        return array_sum(array_map('count', (new ReflectionProperty(SharedResolution::class, 'waits'))->getValue()));
    }
}

#[Bind(CoroutineAlternateService::class, environments: 'production')]
#[Singleton]
interface CoroutineBoundService
{
}

#[Bind(CoroutineAlternateService::class, environments: 'testing')]
class CoroutineDefaultService
{
}

class CoroutineAlternateService extends CoroutineDefaultService implements CoroutineBoundService
{
    public function __construct(public string $name = 'default')
    {
    }
}

class CoroutineCoordinatedDependency
{
}

class CoroutineCoordinatedService
{
    public static int $constructions = 0;

    public function __construct(public readonly CoroutineCoordinatedDependency $dependency)
    {
        ++self::$constructions;
    }
}

interface CoroutineImplicitLifetimeContract
{
}

class CoroutineImplicitLifetimeDependency
{
}

class CoroutineImplicitLifetimeConcrete implements CoroutineImplicitLifetimeContract
{
    public function __construct(public readonly CoroutineImplicitLifetimeDependency $dependency)
    {
    }
}

class CoroutineTransientService implements Transient
{
    public static int $constructions = 0;

    public function __construct(public readonly CoroutineCoordinatedDependency $dependency)
    {
        ++self::$constructions;
    }
}
