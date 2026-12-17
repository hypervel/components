<?php

declare(strict_types=1);

namespace Hypervel\Tests\Di\Aop;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Di\Aop\AbstractAspect;
use Hypervel\Di\Aop\AspectCollector;
use Hypervel\Di\Aop\AspectManager;
use Hypervel\Di\Aop\ProceedingJoinPoint;
use Hypervel\Di\Aop\ProxyDispatcher;
use Hypervel\Tests\Di\Fixtures\Aspect\NoProcessAspect;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use ValueError;
use WeakReference;

use function array_key_exists;
use function array_keys;
use function Hypervel\Coroutine\parallel;
use function usleep;

class ProxyDispatcherTest extends TestCase
{
    public function testDispatchesTheOriginalMethodWithoutMatchingAspects(): void
    {
        $target = new ProxyDispatcherTarget('original');

        $result = ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'combine',
            $this->arguments(['value' => 'first', 'rest' => ['second', 'named' => 'third']]),
            static fn (array $arguments): array => $target->combine($arguments['value'], ...$arguments['rest']),
            $target
        );

        $this->assertSame(['first', 'second', 'named' => 'third'], $result);
        $this->assertNotNull(AspectManager::get(ProxyDispatcherTarget::class, 'combine'));
    }

    public function testPublishesAndReusesTheCompletePrioritizedAspectChain(): void
    {
        AspectCollector::setAround(DispatcherIncrementAspect::class, [
            ProxyDispatcherTarget::class . '::number',
            ProxyDispatcherTarget::class . '::number',
        ], 20);
        AspectCollector::setAround(DispatcherDoubleAspect::class, [
            ProxyDispatcherTarget::class . '::number',
        ], 10);

        $target = new ProxyDispatcherTarget;
        $arguments = $this->arguments(['value' => 2]);

        $this->assertSame(5, ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'number',
            $arguments,
            $this->number($target),
            $target
        ));
        $chain = AspectManager::get(ProxyDispatcherTarget::class, 'number');

        $this->assertSame(5, ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'number',
            $arguments,
            $this->number($target),
            $target
        ));
        $this->assertSame($chain, AspectManager::get(ProxyDispatcherTarget::class, 'number'));
    }

    public function testRuleChangesInvalidatePreviouslyCompiledChains(): void
    {
        $target = new ProxyDispatcherTarget;
        $dispatch = fn (): mixed => ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'number',
            $this->arguments(['value' => 2]),
            $this->number($target),
            $target
        );

        $this->assertSame(2, $dispatch());

        AspectCollector::setAround(DispatcherIncrementAspect::class, [ProxyDispatcherTarget::class . '::number'], 20);
        $this->assertSame(3, $dispatch());

        AspectCollector::setAround(DispatcherDoubleAspect::class, [ProxyDispatcherTarget::class . '::number'], 10);
        $this->assertSame(5, $dispatch());

        AspectCollector::setAround(DispatcherIncrementAspect::class, [ProxyDispatcherTarget::class . '::number'], 5);
        $this->assertSame(6, $dispatch());

        AspectCollector::forgetAspect(DispatcherIncrementAspect::class);
        $this->assertSame(4, $dispatch());

        AspectCollector::flushState();
        $this->assertSame(2, $dispatch());
    }

    public function testAspectMayShortCircuitWithoutImplementingAroundInterface(): void
    {
        AspectCollector::setAround(NoProcessAspect::class, [ProxyDispatcherTarget::class . '::number']);

        $this->assertTrue(ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'number',
            [],
            static fn (): never => throw new RuntimeException('The original method must not run.'),
            null
        ));
    }

    public function testCachedChainResolvesReboundAspectsFromTheCurrentContainer(): void
    {
        AspectCollector::setAround(DispatcherCallbackAspect::class, [ProxyDispatcherTarget::class . '::number']);
        $target = new ProxyDispatcherTarget;
        $dispatch = fn (): mixed => ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'number',
            $this->arguments(['value' => 2]),
            $this->number($target),
            $target
        );

        Container::getInstance()->instance(DispatcherCallbackAspect::class, new DispatcherCallbackAspect(
            static fn (ProceedingJoinPoint $point): mixed => $point->process() + 1
        ));
        $this->assertSame(3, $dispatch());

        Container::getInstance()->instance(DispatcherCallbackAspect::class, new DispatcherCallbackAspect(
            static fn (ProceedingJoinPoint $point): mixed => $point->process() + 2
        ));
        $this->assertSame(4, $dispatch());

        Container::setInstance(new Container);
        Container::getInstance()->instance(DispatcherCallbackAspect::class, new DispatcherCallbackAspect(
            static fn (ProceedingJoinPoint $point): mixed => $point->process() + 3
        ));
        $this->assertSame(5, $dispatch());
    }

    public function testCachedChainKeepsConcurrentInvocationStateSeparate(): void
    {
        AspectCollector::setAround(DispatcherScopedAspect::class, [ProxyDispatcherTarget::class . '::name']);
        Container::getInstance()->scoped(DispatcherScopedAspect::class);

        $dispatch = function (string $name): mixed {
            $target = new ProxyDispatcherTarget($name);

            return ProxyDispatcher::dispatch(
                ProxyDispatcherTarget::class,
                'name',
                $this->arguments([]),
                $target->name(...),
                $target
            );
        };

        $this->assertSame([
            ['first', 'first', 'first'],
            ['second', 'second', 'second'],
        ], parallel([
            fn (): mixed => $dispatch('first'),
            fn (): mixed => $dispatch('second'),
        ]));
    }

    public function testNestedDispatchDoesNotReplaceTheOuterJoinPoint(): void
    {
        AspectCollector::setAround(DispatcherCallbackAspect::class, [ProxyDispatcherTarget::class . '::number']);
        $target = new ProxyDispatcherTarget;
        Container::getInstance()->instance(DispatcherCallbackAspect::class, new DispatcherCallbackAspect(
            function (ProceedingJoinPoint $point) use ($target): int {
                if ($point->arguments['keys']['value'] === 2) {
                    return $point->process();
                }

                $inner = ProxyDispatcher::dispatch(
                    ProxyDispatcherTarget::class,
                    'number',
                    $this->arguments(['value' => 2]),
                    $this->number($target),
                    $target
                );

                return $inner + $point->process();
            }
        ));

        $this->assertSame(5, ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'number',
            $this->arguments(['value' => 3]),
            $this->number($target),
            $target
        ));
    }

    public function testOriginalMethodBypassAndExceptionsPreserveTheCachedChain(): void
    {
        AspectCollector::setAround(DispatcherCallbackAspect::class, [ProxyDispatcherTarget::class . '::number'], 20);
        AspectCollector::setAround(DispatcherIncrementAspect::class, [ProxyDispatcherTarget::class . '::number'], 10);
        $exception = new RuntimeException('Original failure');
        Container::getInstance()->instance(DispatcherCallbackAspect::class, new DispatcherCallbackAspect(
            static fn (ProceedingJoinPoint $point): mixed => $point->arguments['keys']['value'] === 2
                ? $point->processOriginalMethod()
                : $point->process()
        ));

        try {
            ProxyDispatcher::dispatch(
                ProxyDispatcherTarget::class,
                'number',
                $this->arguments(['value' => 1]),
                static fn (): never => throw $exception,
                null
            );
            $this->fail('The original exception must propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }

        $target = new ProxyDispatcherTarget;
        $this->assertSame(2, ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'number',
            $this->arguments(['value' => 2]),
            $this->number($target),
            $target
        ));
        $this->assertSame(4, ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'number',
            $this->arguments(['value' => 3]),
            $this->number($target),
            $target
        ));
    }

    #[DataProvider('failedFirstAttempts')]
    public function testAspectMayContinueAgainAfterTheChainThrows(bool $innerAspectFails): void
    {
        AspectCollector::setAround(DispatcherCallbackAspect::class, [ProxyDispatcherTarget::class . '::number'], 20);
        AspectCollector::setAround(DispatcherInnerCallbackAspect::class, [ProxyDispatcherTarget::class . '::number'], 10);
        $innerRuns = 0;
        $originalRuns = 0;
        Container::getInstance()->instance(DispatcherCallbackAspect::class, new DispatcherCallbackAspect(
            static function (ProceedingJoinPoint $point): mixed {
                try {
                    return $point->process();
                } catch (RuntimeException) {
                    return $point->process();
                }
            }
        ));
        Container::getInstance()->instance(DispatcherInnerCallbackAspect::class, new DispatcherInnerCallbackAspect(
            static function (ProceedingJoinPoint $point) use (&$innerRuns, $innerAspectFails): mixed {
                if (++$innerRuns === 1 && $innerAspectFails) {
                    throw new RuntimeException('The first attempt failed.');
                }

                return $point->process() + 1;
            }
        ));

        $result = ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'number',
            $this->arguments(['value' => 2]),
            static function (array $arguments) use (&$originalRuns, $innerAspectFails): int {
                if (++$originalRuns === 1 && ! $innerAspectFails) {
                    throw new RuntimeException('The first attempt failed.');
                }

                return $arguments['value'];
            },
            null
        );

        $this->assertSame(3, $result);
        $this->assertSame(2, $innerRuns);
    }

    public static function failedFirstAttempts(): array
    {
        return [
            'an inner aspect throws' => [true],
            'the original method throws' => [false],
        ];
    }

    public function testShortCircuitedInvocationIsNotRetainedByTheCachedChain(): void
    {
        AspectCollector::setAround(DispatcherCallbackAspect::class, [ProxyDispatcherTarget::class . '::name']);
        $pointReference = null;
        Container::getInstance()->instance(DispatcherCallbackAspect::class, new DispatcherCallbackAspect(
            static function (ProceedingJoinPoint $point) use (&$pointReference): bool {
                $pointReference = WeakReference::create($point);

                return true;
            }
        ));
        $target = new ProxyDispatcherTarget;
        $targetReference = WeakReference::create($target);

        $this->assertTrue(ProxyDispatcher::dispatch(
            ProxyDispatcherTarget::class,
            'name',
            $this->arguments([]),
            $target->name(...),
            $target
        ));
        unset($target);

        $this->assertNotNull($pointReference);
        $this->assertNull($pointReference->get());
        $this->assertNull($targetReference->get());
    }

    public function testReconstructsVisibleArguments(): void
    {
        $this->assertSame(
            ['changed', 'second', 'third'],
            ProxyDispatcher::resolveArguments(3, ['changed', 'second'], ['third', 'named' => 'ignored'])
        );
        $this->assertSame(
            ['changed'],
            ProxyDispatcher::resolveArguments(1, ['changed', 'second'], ['third'])
        );
        $this->assertSame(
            'second',
            ProxyDispatcher::resolveArgument(2, ['first', 'second'], [], 1)
        );
    }

    public function testRejectsAnInvalidVisibleArgumentPosition(): void
    {
        $this->expectException(ValueError::class);
        $this->expectExceptionMessageIs(
            'func_get_arg(): Argument #1 ($position) must be less than the number of the arguments passed '
            . 'to the currently executed function'
        );

        ProxyDispatcher::resolveArgument(1, ['first'], [], 1);
    }

    public function testResolvesPositionsAcrossFixedAndVariadicArguments(): void
    {
        $this->assertNull(ProxyDispatcher::resolveArgument(3, [null], ['second', 'third'], 0));
        $this->assertSame('second', ProxyDispatcher::resolveArgument(3, [null], ['second', 'third'], 1));
        $this->assertSame('third', ProxyDispatcher::resolveArgument(3, [null], ['second', 'third'], 2));
        $this->assertSame('second', ProxyDispatcher::resolveArgument(2, [5 => 'first', 0 => 'second'], [], 1));
        $this->assertSame('second', ProxyDispatcher::resolveArgument(2, ['first'], [3 => 'second'], 1));
    }

    public function testCapturingByValueDetachesReferencesAndExcludesNamedArguments(): void
    {
        $first = 1;
        $arguments = [&$first, 2];
        $captured = ProxyDispatcher::captureVariadicArguments($arguments, 2, false);
        $first = 3;

        $this->assertSame([1, 2], $captured);
        $named = ['named' => 4];
        $this->assertSame([], ProxyDispatcher::captureVariadicArguments($named, 0, false));
    }

    public function testCapturesOnlyOriginalPositionalVariadicsByValue(): void
    {
        $arguments = ['first', 'second', 'named' => 'third'];
        $captured = ProxyDispatcher::captureVariadicArguments($arguments, 1, false);

        $arguments[0] = 'changed';

        $this->assertSame(['first'], $captured);
    }

    public function testCapturesOriginalPositionalVariadicsByReference(): void
    {
        $first = 'first';
        $second = 'second';
        $arguments = [&$first, &$second, 'named' => 'third'];
        $captured = ProxyDispatcher::captureVariadicArguments($arguments, 2, true);

        $captured[0] = 'changed';
        $captured[1] = 'updated';

        $this->assertSame(['changed', 'updated'], [$first, $second]);
    }

    /**
     * Build the argument structure consumed by ProceedingJoinPoint.
     *
     * @param array<string, mixed> $values
     */
    private function arguments(array $values): array
    {
        return [
            'order' => array_keys($values),
            'keys' => $values,
            'variadic' => array_key_exists('rest', $values) ? 'rest' : '',
        ];
    }

    /**
     * Build the original-method closure for number(), reading its parameter from the named map as generated proxies do.
     *
     * @return Closure(array<string, mixed>): int
     */
    private function number(ProxyDispatcherTarget $target): Closure
    {
        return static fn (array $arguments): int => $target->number($arguments['value']);
    }
}

class ProxyDispatcherTarget
{
    public function __construct(public string $value = '')
    {
    }

    public function combine(string $value, string ...$rest): array
    {
        return [$value, ...$rest];
    }

    public function number(int $value): int
    {
        return $value;
    }

    public function name(): string
    {
        return $this->value;
    }
}

class DispatcherIncrementAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return $proceedingJoinPoint->process() + 1;
    }
}

class DispatcherDoubleAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return $proceedingJoinPoint->process() * 2;
    }
}

class DispatcherCallbackAspect extends AbstractAspect
{
    /**
     * Create an aspect using the supplied test callback.
     */
    public function __construct(private Closure $callback)
    {
    }

    /**
     * Invoke the test's aspect callback.
     */
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return ($this->callback)($proceedingJoinPoint);
    }
}

class DispatcherInnerCallbackAspect extends DispatcherCallbackAspect
{
}

class DispatcherScopedAspect extends AbstractAspect
{
    private string $value;

    /**
     * Read invocation state after another coroutine has entered the chain.
     */
    public function process(ProceedingJoinPoint $proceedingJoinPoint): array
    {
        $this->value = $proceedingJoinPoint->getInstance()->value;
        usleep(1000);

        return [$this->value, $proceedingJoinPoint->getInstance()->value, $proceedingJoinPoint->process()];
    }
}
