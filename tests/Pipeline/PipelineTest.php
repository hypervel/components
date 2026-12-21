<?php

declare(strict_types=1);

namespace Hypervel\Tests\Pipeline;

use Closure;
use Exception;
use Hypervel\Container\Container;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Pipeline\PipeDescriptor;
use Hypervel\Pipeline\Pipeline;
use Hypervel\Tests\Pipeline\Fixtures\FooPipeline;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Throwable;

use function implode;
use function is_int;
use function rand;
use function spl_autoload_register;
use function spl_autoload_unregister;

class PipelineTest extends TestCase
{
    use VerifiesDoubles;

    public function testPipelineBasicUsage(): void
    {
        $pipeTwo = function ($piped, $next) {
            $_SERVER['__test.pipe.two'] = $piped;

            return $next($piped);
        };

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeOne::class, $pipeTwo])
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);
        $this->assertSame('foo', $_SERVER['__test.pipe.two']);

        unset($_SERVER['__test.pipe.one'], $_SERVER['__test.pipe.two']);
    }

    public function testPipelineUsageWithObjects(): void
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([new PipelineTestPipeOne])
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineUsageWithInvokableObjects(): void
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([new PipelineTestPipeTwo])
            ->then(
                function ($piped) {
                    return $piped;
                }
            );

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineUsageWithCallable(): void
    {
        $function = function ($piped, $next) {
            $_SERVER['__test.pipe.one'] = 'foo';

            return $next($piped);
        };

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([$function])
            ->then(
                function ($piped) {
                    return $piped;
                }
            );

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);

        $result = (new Pipeline(new Container))
            ->send('bar')
            ->through($function)
            ->thenReturn();

        $this->assertSame('bar', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineUsageWithPipe(): void
    {
        $object = new stdClass;

        $object->value = 0;

        $function = function ($object, $next) {
            ++$object->value;

            return $next($object);
        };

        $result = (new Pipeline(new Container))
            ->send($object)
            ->through([$function])
            ->pipe([$function])
            ->then(
                function ($piped) {
                    return $piped;
                }
            );

        $this->assertSame($object, $result);
        $this->assertEquals(2, $object->value);
    }

    public function testPipelineThroughMethodOverwritesPreviouslySetAndAppendedPipes(): void
    {
        $object = new stdClass;

        $object->value = 0;

        $function = function ($object, $next) {
            ++$object->value;

            return $next($object);
        };

        $result = (new Pipeline(new Container))
            ->send($object)
            ->through([$function])
            ->pipe([$function])
            ->through([$function])
            ->then(fn ($piped) => $piped);

        $this->assertSame($object, $result);
        $this->assertEquals(1, $object->value);
    }

    public function testPipelineUsageWithInvokableClass(): void
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeTwo::class])
            ->then(
                function ($piped) {
                    return $piped;
                }
            );

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testThenMethodIsNotCalledIfThePipeReturns(): void
    {
        $_SERVER['__test.pipe.then'] = '(*_*)';
        $_SERVER['__test.pipe.second'] = '(*_*)';

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([
                fn ($value, $next) => 'm(-_-)m',
                fn ($value, $next) => $_SERVER['__test.pipe.second'] = 'm(-_-)m',
            ])
            ->then(function ($piped) {
                $_SERVER['__test.pipe.then'] = '(0_0)';

                return $piped;
            });

        $this->assertSame('m(-_-)m', $result);
        // The then callback is not called.
        $this->assertSame('(*_*)', $_SERVER['__test.pipe.then']);
        // The second pipe is not called.
        $this->assertSame('(*_*)', $_SERVER['__test.pipe.second']);

        unset($_SERVER['__test.pipe.then']);
    }

    public function testThenMethodInputValue(): void
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([function ($value, $next) {
                $value = $next('::not_foo::');

                $_SERVER['__test.pipe.return'] = $value;

                return 'pipe::' . $value;
            }])
            ->then(function ($piped) {
                $_SERVER['__test.then.arg'] = $piped;

                return 'then' . $piped;
            });

        $this->assertSame('pipe::then::not_foo::', $result);
        $this->assertSame('::not_foo::', $_SERVER['__test.then.arg']);

        unset($_SERVER['__test.then.arg'], $_SERVER['__test.pipe.return']);
    }

    public function testPipelineUsageWithParameters(): void
    {
        $parameters = ['one', 'two'];

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through(PipelineTestParameterPipe::class . ':' . implode(',', $parameters))
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertEquals($parameters, $_SERVER['__test.pipe.parameters']);

        unset($_SERVER['__test.pipe.parameters']);
    }

    public function testPipelineUsageWithAnImmutablePipeDescriptor(): void
    {
        $descriptor = PipeDescriptor::fromString(PipelineTestParameterPipe::class . ':one,two');

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through($descriptor)
            ->then(fn ($piped) => $piped);

        $this->assertSame('foo', $result);
        $this->assertSame(['one', 'two'], $_SERVER['__test.pipe.parameters']);

        unset($_SERVER['__test.pipe.parameters']);
    }

    public function testPipeDescriptorUsesThePipelineMethodWhenNoneIsSpecified(): void
    {
        $result = (new Pipeline(new Container))->send('data')
            ->through(PipeDescriptor::fromString(PipelineTestPartialMethodPipe::class))
            ->via('missingMethod')
            ->then(fn (mixed $piped): mixed => $piped);

        $this->assertSame('data:invoked', $result);
    }

    public function testPipeDescriptorIsResolvedThroughTheContainerAccessor(): void
    {
        $accessorContainer = new Container;
        $accessorContainer->bind('accessor.pipe', fn () => new PipelineTestPipeTwo);

        $result = (new PipelineTestAccessorPipeline(new Container, $accessorContainer))->send('foo')
            ->through(new PipeDescriptor('accessor.pipe'))
            ->then(fn (mixed $piped): mixed => $piped);

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testByReferencePipesCannotReplaceThePassableGivenToTheExceptionHandler(): void
    {
        foreach ([
            new PipeDescriptor(PipelineTestReferencePipe::class),
            PipelineTestReferencePipe::class,
            PipelineTestReferencePipe::class . ':one',
            new PipelineTestReferencePipe,
        ] as $pipe) {
            $result = (new PipelineTestExceptionPassablePipeline(new Container))->send('original')
                ->through($pipe)
                ->thenReturn();

            $this->assertSame('original', $result);
        }
    }

    #[TestWith(['example:invalid', 'parse'])]
    #[TestWith(['UnloadedPipelineMiddleware::handle', 'autoload'])]
    #[TestWith([['UnloadedPipelineMiddleware', 'handle'], 'autoload'])]
    public function testReusablePipelineParsesOrAutoloadsPipesOnlyWhenReached(string|array $pipe, string $operation): void
    {
        $pipeline = new class extends PipelineTestExceptionPassablePipeline {
            public array $events = [];

            /**
             * Fail when the pipeline reaches the invalid pipe.
             */
            protected function parsePipeString(string $pipe): array
            {
                $this->events[] = 'parse';

                throw new RuntimeException('Invalid pipe parameters.');
            }
        };
        $autoload = static function (string $class) use ($pipeline): void {
            if ($class === 'UnloadedPipelineMiddleware') {
                $pipeline->events[] = 'autoload';

                throw new RuntimeException('Cannot load middleware.');
            }
        };

        spl_autoload_register($autoload);
        try {
            $run = $pipeline->through([
                static fn (string $value, Closure $next): string => $value === 'stop' ? 'stopped' : $next($value),
                $pipe,
            ])->finally(static function (string $value) use ($pipeline): void {
                $pipeline->events[] = $value;
            })->toClosure(static fn (): string => 'destination');

            $this->assertSame('stopped', $run('stop'));
            $this->assertSame('continue', $run('continue'));
            $this->assertSame(['stop', $operation, 'continue'], $pipeline->events);
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    public function testReusablePipelineDistinguishesCallablesFromServiceNames(): void
    {
        $run = (new Pipeline)->through([
            'array_filter',
            [new PipelineTestAppendPipe(':array'), 'handle'],
            new PipelineTestPartialMethodPipe,
        ])->toClosure(static fn (string $value): bool => $value === 'keep:array:invoked');

        $this->assertSame(['keep'], $run(['keep', 'drop']));
    }

    public function testPipeDescriptorPreservesLazyContainerResolutionAndCallableFallback(): void
    {
        $container = new Container;
        $container->bind(PipelineTestUnreachablePipe::class);
        $container->bind(PipelineTestPipeOne::class, fn () => new PipelineTestPipeTwo);

        $result = (new Pipeline($container))->send('data')
            ->through([
                new PipeDescriptor(PipelineTestShortCircuitPipe::class),
                new PipeDescriptor(PipelineTestUnreachablePipe::class),
            ])
            ->then(fn (mixed $piped): mixed => $piped);

        $this->assertSame('short-circuited', $result);
        $this->assertArrayNotHasKey('__test.pipe.unreachable', $_SERVER);

        $result = (new Pipeline($container))->send('foo')
            ->through(new PipeDescriptor(PipelineTestPipeOne::class))
            ->then(fn (mixed $piped): mixed => $piped);

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineViaChangesTheMethodBeingCalledOnThePipes(): void
    {
        $pipelineInstance = new Pipeline(new Container);
        $result = $pipelineInstance->send('data')
            ->through(PipelineTestPipeOne::class)
            ->via('differentMethod')
            ->then(function ($piped) {
                return $piped;
            });
        $this->assertSame('data', $result);
    }

    public function testCompiledClosureCanProcessIndependentValuesAndBindings(): void
    {
        $container = new Container;
        $container->bind(PipelineTestPipeOne::class, fn () => new PipelineTestAppendPipe(':first'));

        $pipeline = (new Pipeline($container))
            ->through(PipeDescriptor::fromString(PipelineTestPipeOne::class))
            ->toClosure(fn (mixed $value): mixed => $value);

        $this->assertSame('foo:first', $pipeline('foo'));

        $container->bind(PipelineTestPipeOne::class, fn () => new PipelineTestAppendPipe(':second'));

        $this->assertSame('foo:second', $pipeline('foo'));
    }

    public function testCompiledClosureAppliesFinallyToEveryInvocation(): void
    {
        $finalized = [];
        $pipeline = (new Pipeline(new Container))
            ->finally(function (mixed $value) use (&$finalized): void {
                $finalized[] = $value;
            })
            ->toClosure(fn (string $value): string => $value . ':processed');

        $this->assertSame('first:processed', $pipeline('first'));
        $this->assertSame('second:processed', $pipeline('second'));
        $this->assertSame(['first', 'second'], $finalized);
    }

    public function testCompiledClosureAppliesFinallyWhenAnInvocationThrows(): void
    {
        $exception = new Exception('Failed: request');
        $finalized = [];
        $pipeline = (new Pipeline(new Container))
            ->finally(function (mixed $value) use (&$finalized): void {
                $finalized[] = $value;
            })
            ->toClosure(static fn (string $value): never => throw $exception);

        try {
            $pipeline('request');
            $this->fail('Expected the compiled pipeline to throw.');
        } catch (Exception $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertSame(['request'], $finalized);
    }

    public function testCompiledClosureAppliesTransactionToEveryInvocation(): void
    {
        $container = new Container;
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('transaction')->times(2)->resolves(fn (callable $callback) => $callback());
        $manager = Double::for(DatabaseManager::class)->strict();
        $manager->expects('connection')->times(2)->with(null)->returns($connection);
        $container->instance('db', $manager);

        $pipeline = (new Pipeline($container))
            ->withinTransaction()
            ->toClosure(fn (string $value): string => $value . ':processed');

        $this->assertSame('first:processed', $pipeline('first'));
        $this->assertSame('second:processed', $pipeline('second'));
    }

    public function testPipelineViaDispatchesPerMethodForTheSamePipeClass(): void
    {
        $container = new Container;

        // The pipe defines handle() but not missingMethod(), so piping it
        // through the latter has to fall back to __invoke rather than reuse
        // whatever the previous pipeline resolved for the same class.
        $handled = (new Pipeline($container))->send('data')
            ->through(PipelineTestPartialMethodPipe::class)
            ->then(fn (mixed $piped): mixed => $piped);

        $invoked = (new Pipeline($container))->send('data')
            ->through(PipelineTestPartialMethodPipe::class)
            ->via('missingMethod')
            ->then(fn (mixed $piped): mixed => $piped);

        $handledAgain = (new Pipeline($container))->send('data')
            ->through(PipelineTestPartialMethodPipe::class)
            ->then(fn (mixed $piped): mixed => $piped);

        $this->assertSame('data:handled', $handled);
        $this->assertSame('data:invoked', $invoked, 'A missing pipe method did not fall back to __invoke.');
        $this->assertSame('data:handled', $handledAgain);
    }

    public function testPipelineResolvesPipesOnlyWhenReached(): void
    {
        $container = new Container;
        $container->bind(PipelineTestUnreachablePipe::class);

        $result = (new Pipeline($container))->send('data')
            ->through([PipelineTestShortCircuitPipe::class, PipelineTestUnreachablePipe::class])
            ->then(fn (mixed $piped): mixed => $piped);

        $this->assertSame('short-circuited', $result);
        $this->assertArrayNotHasKey(
            '__test.pipe.unreachable',
            $_SERVER,
            'A pipe was constructed even though an earlier pipe never called next().'
        );
    }

    public function testPipelineThrowsExceptionOnResolveWithoutContainer(): void
    {
        $this->expectExceptionObject(new RuntimeException('A container instance has not been passed to the Pipeline.'));

        (new Pipeline)->send('data')
            ->through(PipelineTestPipeOne::class)
            ->then(function (mixed $piped): mixed {
                return $piped;
            });
    }

    public function testPipelineThrowsExceptionWhenUsingTransactionsWithoutContainer(): void
    {
        $this->expectExceptionObject(new RuntimeException('A container instance has not been passed to the Pipeline.'));

        (new Pipeline)->send('data')
            ->through(PipelineTestPipeOne::class)
            ->withinTransaction()
            ->then(function (mixed $piped): mixed {
                return $piped;
            });
    }

    public function testPipelineDelegatesIntegerBackedEnumTransactionConnection(): void
    {
        $container = new Container;
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('transaction')->resolves(fn (callable $callback) => $callback());
        $manager = Double::for(DatabaseManager::class)->strict();
        $manager->expects('connection')->with(PipelineConnectionName::Zero)->returns($connection);
        $container->instance('db', $manager);

        $result = (new Pipeline($container))
            ->send('data')
            ->withinTransaction(PipelineConnectionName::Zero)
            ->thenReturn();

        $this->assertSame('data', $result);
    }

    public function testPipelineThenReturnMethodRunsPipelineThenReturnsPassable(): void
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeOne::class])
            ->thenReturn();

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineConditionable(): void
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->when(true, function (Pipeline $pipeline) {
                $pipeline->pipe([PipelineTestPipeOne::class]);
            })
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);
        unset($_SERVER['__test.pipe.one']);

        $_SERVER['__test.pipe.one'] = null;
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->when(false, function (Pipeline $pipeline) {
                $pipeline->pipe([PipelineTestPipeOne::class]);
            })
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertNull($_SERVER['__test.pipe.one']);
        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineFinally(): void
    {
        $pipeTwo = function (string $piped, Closure $next): void {
            $_SERVER['__test.pipe.two'] = $piped;

            $next($piped);
        };

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeOne::class, $pipeTwo])
            ->finally(function (string $piped): void {
                $_SERVER['__test.pipe.finally'] = $piped;
            })
            ->then(function (string $piped): string {
                return $piped;
            });

        $this->assertNull($result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);
        $this->assertSame('foo', $_SERVER['__test.pipe.two']);
        $this->assertSame('foo', $_SERVER['__test.pipe.finally']);

        unset($_SERVER['__test.pipe.one'], $_SERVER['__test.pipe.two'], $_SERVER['__test.pipe.finally']);
    }

    public function testPipelineFinallyMethodWhenChainIsStopped(): void
    {
        $pipeTwo = function (string $piped): void {
            $_SERVER['__test.pipe.two'] = $piped;
        };

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeOne::class, $pipeTwo])
            ->finally(function (string $piped): void {
                $_SERVER['__test.pipe.finally'] = $piped;
            })
            ->then(function (string $piped): string {
                return $piped;
            });

        $this->assertNull($result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);
        $this->assertSame('foo', $_SERVER['__test.pipe.two']);
        $this->assertSame('foo', $_SERVER['__test.pipe.finally']);

        unset($_SERVER['__test.pipe.one'], $_SERVER['__test.pipe.two'], $_SERVER['__test.pipe.finally']);
    }

    public function testPipelineFinallyOrder(): void
    {
        $std = new stdClass;

        $result = (new Pipeline(new Container))
            ->send($std)
            ->through([
                function ($std, $next) {
                    $std->value = 1;

                    return $next($std);
                },
                function ($std, $next) {
                    ++$std->value;

                    return $next($std);
                },
            ])->finally(function ($std) {
                $this->assertSame(3, $std->value);

                ++$std->value;
            })->then(function ($std) {
                ++$std->value;

                return $std;
            });

        $this->assertSame(4, $std->value);
        $this->assertSame(4, $result->value);
    }

    public function testPipelineFinallyWhenExceptionOccurs(): void
    {
        $std = new stdClass;

        $this->expectExceptionObject(new Exception('My Exception: 1'));

        try {
            (new Pipeline(new Container))
                ->send($std)
                ->through([
                    function (stdClass $std, Closure $next): mixed {
                        $std->value = 1;

                        return $next($std);
                    },
                    function (stdClass $std): never {
                        throw new Exception('My Exception: ' . $std->value);
                    },
                ])->finally(function (stdClass $std): void {
                    $this->assertSame(1, $std->value);

                    ++$std->value;
                })->then(function (stdClass $std): stdClass {
                    $std->value = 0;

                    return $std;
                });
        } catch (Exception $e) {
            $this->assertSame('My Exception: 1', $e->getMessage());
            $this->assertSame(2, $std->value);

            throw $e;
        }
    }

    public function testHandleCarry(): void
    {
        $result = (new FooPipeline(new Container))
            ->send($id = rand(0, 99))
            ->through([PipelineTestPipeOne::class])
            ->via('incr')
            ->then(static function ($passable) {
                if (is_int($passable)) {
                    $passable += 3;
                }

                return $passable;
            });

        $this->assertSame($id + 6, $result);
    }

    public function testPipelineMacro(): void
    {
        Pipeline::macro('customMethod', function ($value) {
            return 'custom_' . $value;
        });

        $pipeline = new Pipeline(new Container);
        $this->assertTrue($pipeline->hasMacro('customMethod'));
        $this->assertSame('custom_test', $pipeline->customMethod('test'));
    }

    public function testPipelineMacroWithThis(): void
    {
        Pipeline::macro('getPipes', function () {
            return $this->pipes;
        });

        $pipeline = new Pipeline(new Container);
        $pipeline->through(['pipe1', 'pipe2']);

        $this->assertEquals(['pipe1', 'pipe2'], $pipeline->getPipes());
    }

    public function testPipelineHasMacro(): void
    {
        Pipeline::macro('existingMacro', function () {
            return 'exists';
        });

        $pipeline = new Pipeline(new Container);

        $this->assertTrue($pipeline->hasMacro('existingMacro'));
        $this->assertFalse($pipeline->hasMacro('nonExistingMacro'));
    }

    public function testPipelineMacroOverwrite(): void
    {
        Pipeline::macro('testMacro', function () {
            return 'first';
        });

        $pipeline = new Pipeline(new Container);
        $this->assertSame('first', $pipeline->testMacro());

        Pipeline::macro('testMacro', function () {
            return 'second';
        });

        $pipeline2 = new Pipeline(new Container);
        $this->assertSame('second', $pipeline2->testMacro());
    }
}

enum PipelineConnectionName: int
{
    case Zero = 0;
}

class PipelineTestAccessorPipeline extends Pipeline
{
    public function __construct(Container $container, private readonly Container $accessorContainer)
    {
        parent::__construct($container);
    }

    protected function getContainer(): Container
    {
        return $this->accessorContainer;
    }
}

class PipelineTestExceptionPassablePipeline extends Pipeline
{
    protected function handleException(mixed $passable, Throwable $e): mixed
    {
        return $passable;
    }
}

class PipelineTestReferencePipe
{
    public function handle(mixed &$piped, Closure $next): mixed
    {
        $piped = 'replaced';

        throw new RuntimeException('The pipe failed.');
    }
}

class PipelineTestPipeOne
{
    public function handle($piped, $next)
    {
        $_SERVER['__test.pipe.one'] = $piped;

        return $next($piped);
    }

    public function differentMethod($piped, $next)
    {
        return $next($piped);
    }

    public function incr($piped, $next)
    {
        return $next(++$piped);
    }
}

class PipelineTestPipeTwo
{
    public function __invoke($piped, $next)
    {
        $_SERVER['__test.pipe.one'] = $piped;

        return $next($piped);
    }
}

class PipelineTestAppendPipe
{
    public function __construct(private readonly string $suffix)
    {
    }

    public function handle(mixed $piped, Closure $next): mixed
    {
        return $next($piped . $this->suffix);
    }
}

class PipelineTestParameterPipe
{
    public function handle($piped, $next, $parameter1 = null, $parameter2 = null)
    {
        $_SERVER['__test.pipe.parameters'] = [$parameter1, $parameter2];

        return $next($piped);
    }
}

class PipelineTestShortCircuitPipe
{
    public function handle(mixed $piped, Closure $next): string
    {
        return 'short-circuited';
    }
}

class PipelineTestPartialMethodPipe
{
    public function handle(mixed $piped, Closure $next): mixed
    {
        return $next($piped . ':handled');
    }

    public function __invoke(mixed $piped, Closure $next): mixed
    {
        return $next($piped . ':invoked');
    }
}

class PipelineTestUnreachablePipe
{
    public function __construct()
    {
        $_SERVER['__test.pipe.unreachable'] = true;
    }

    public function handle(mixed $piped, Closure $next): mixed
    {
        return $next($piped);
    }
}
