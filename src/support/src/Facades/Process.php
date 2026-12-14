<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Closure;
use Hypervel\Process\Factory;
use Hypervel\Support\Attributes\TestsOnly;

/**
 * @method static \Hypervel\Process\PendingProcess command(array<array-key, string>|string $command)
 * @method static \Hypervel\Process\PendingProcess env(array<string, false|string|\Stringable> $environment)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static \Hypervel\Process\PendingProcess forever()
 * @method static bool hasMacro(string $name)
 * @method static \Hypervel\Process\PendingProcess idleTimeout(\Carbon\CarbonInterval|int $timeout)
 * @method static \Hypervel\Process\PendingProcess inheritStdio(bool $inheritStdio = true)
 * @method static \Hypervel\Process\PendingProcess input(null|bool|float|int|resource|string|\Traversable<mixed, mixed> $input)
 * @method static void macro(string $name, callable|object $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static \Hypervel\Process\PendingProcess options(array<string, mixed> $options)
 * @method static \Hypervel\Process\PendingProcess path(string $path)
 * @method static \Hypervel\Process\PendingProcess quietly()
 * @method static \Hypervel\Contracts\Process\ProcessResult run(null|array<array-key, string>|string $command = null, callable|null $output = null)
 * @method static \Hypervel\Contracts\Process\InvokedProcess start(null|array<array-key, string>|string $command = null, callable|null $output = null)
 * @method static bool supportsTty()
 * @method static \Hypervel\Process\PendingProcess timeout(\Carbon\CarbonInterval|int $timeout)
 * @method static \Hypervel\Process\PendingProcess tty(bool $tty = true)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Process\PendingProcess|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Process\PendingProcess, bool>|TUnlessReturnType : \Hypervel\Process\PendingProcess|TUnlessReturnType) : \Hypervel\Process\PendingProcess|TUnlessReturnType) unless<TUnlessParameter, TUnlessReturnType = never>(null|Closure(\Hypervel\Process\PendingProcess): TUnlessParameter|TUnlessParameter $value = null, null|callable(\Hypervel\Process\PendingProcess, TUnlessParameter): (null|TUnlessReturnType|void) $callback = null, null|callable(\Hypervel\Process\PendingProcess, TUnlessParameter): (null|TUnlessReturnType|void) $default = null)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Process\PendingProcess|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Process\PendingProcess, bool>|TWhenReturnType : \Hypervel\Process\PendingProcess|TWhenReturnType) : \Hypervel\Process\PendingProcess|TWhenReturnType) when<TWhenParameter, TWhenReturnType = never>(null|Closure(\Hypervel\Process\PendingProcess): TWhenParameter|TWhenParameter $value = null, null|callable(\Hypervel\Process\PendingProcess, TWhenParameter): (null|TWhenReturnType|void) $callback = null, null|callable(\Hypervel\Process\PendingProcess, TWhenParameter): (null|TWhenReturnType|void) $default = null)
 * @method static \Hypervel\Process\PendingProcess withFakeHandlers(array<string, callable> $fakeHandlers)
 * @method static \Hypervel\Process\Factory assertDidntRun(array<array-key, string>|Closure|string $callback)
 * @method static \Hypervel\Process\Factory assertNothingRan()
 * @method static \Hypervel\Process\Factory assertNotRan(array<array-key, string>|Closure|string $callback)
 * @method static \Hypervel\Process\Factory assertRan(array<array-key, string>|Closure|string $callback)
 * @method static \Hypervel\Process\Factory assertRanInOrder(array<int, array<array-key, string>|Closure|string> $callbacks)
 * @method static \Hypervel\Process\Factory assertRanTimes(array<array-key, string>|Closure|string $callback, int $times = 1)
 * @method static \Hypervel\Process\ProcessPoolResults concurrently(callable $callback, callable|null $output = null)
 * @method static \Hypervel\Process\FakeProcessDescription describe()
 * @method static bool isRecording()
 * @method static mixed macroCall(string $method, array<array-key, mixed> $parameters)
 * @method static \Hypervel\Process\PendingProcess newPendingProcess()
 * @method static \Hypervel\Contracts\Process\ProcessResult pipe(array<int, array<array-key, string>|string>|callable $callback, callable|null $output = null)
 * @method static \Hypervel\Process\Pool pool(callable $callback)
 * @method static bool preventingStrayProcesses()
 * @method static \Hypervel\Process\Factory preventStrayProcesses(bool $prevent = true)
 * @method static \Hypervel\Process\Factory record(\Hypervel\Process\PendingProcess $process, \Hypervel\Contracts\Process\ProcessResult $result)
 * @method static \Hypervel\Process\Factory recordIfRecording(\Hypervel\Process\PendingProcess $process, \Hypervel\Contracts\Process\ProcessResult $result)
 * @method static \Hypervel\Process\FakeProcessResult result(array<int, string>|string $output = '', array<int, string>|string $errorOutput = '', int $exitCode = 0)
 * @method static \Hypervel\Process\FakeProcessSequence sequence(array<int, array<int, string>|\Hypervel\Process\FakeProcessDescription|\Hypervel\Contracts\Process\ProcessResult|string> $processes = [])
 *
 * @see \Hypervel\Process\PendingProcess
 * @see \Hypervel\Process\Factory
 */
class Process extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return Factory::class;
    }

    /**
     * Indicate that the process factory should fake processes.
     *
     * Fake handlers and recordings persist on the container-resolved factory for the worker lifetime and affect later calls.
     *
     * @param null|array<array-key, mixed>|Closure $callback
     */
    #[TestsOnly]
    public static function fake(array|Closure|null $callback = null): Factory
    {
        return tap(static::getFacadeRoot(), function ($fake) use ($callback) {
            static::swap($fake->fake($callback));
        });
    }
}
