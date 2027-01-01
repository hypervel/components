<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Testing\Fakes\ExceptionHandlerFake;
use Throwable;

/**
 * @method static void afterResponse((callable(\Symfony\Component\HttpFoundation\Response, Throwable, \Hypervel\Http\Request): mixed) $callback)
 * @method static \Hypervel\Foundation\Exceptions\Handler beforeResponding((callable(\Symfony\Component\HttpFoundation\Response, Throwable, \Hypervel\Http\Request): mixed) $callback)
 * @method static array<array-key, mixed> buildContextForException(Throwable $e)
 * @method static \Hypervel\Foundation\Exceptions\Handler buildContextUsing((\Closure(Throwable, array<array-key, mixed>): array<array-key, mixed>) $contextCallback)
 * @method static array<array-key, mixed> contextForException(Throwable $e)
 * @method static \Hypervel\Foundation\Exceptions\Handler dontReport(array<int, string>|string $exceptions)
 * @method static \Hypervel\Foundation\Exceptions\Handler dontReportWhen<TException of Throwable>((callable(TException): bool) $dontReportWhen)
 * @method static \Hypervel\Foundation\Exceptions\Handler dontRetry(array<int, string>|string $exceptions)
 * @method static \Hypervel\Foundation\Exceptions\Handler dontRetryWhen<TException of Throwable>((callable(TException): bool) $dontRetryWhen)
 * @method static \Hypervel\Foundation\Exceptions\Handler ignore(array<int, string>|string $exceptions)
 * @method static bool isReporting(Throwable $e)
 * @method static \Hypervel\Foundation\Exceptions\Handler level(string $type, string $level)
 * @method static \Hypervel\Foundation\Exceptions\Handler map(\Closure|string $from, \Closure|string|null $to = null)
 * @method static void register()
 * @method static \Symfony\Component\HttpFoundation\Response render(\Hypervel\Http\Request $request, Throwable $e)
 * @method static \Hypervel\Foundation\Exceptions\Handler renderable<TException of Throwable>((callable(TException, \Hypervel\Http\Request): (null|\Symfony\Component\HttpFoundation\Response|void)) $renderUsing)
 * @method static void renderForConsole(\Symfony\Component\Console\Output\OutputInterface $output, Throwable $e)
 * @method static void report(Throwable $e, array<array-key, mixed> $context = [], null|string $level = null)
 * @method static \Hypervel\Foundation\Exceptions\Handler reportable<TException of Throwable>((callable(TException, array<array-key, mixed>): mixed) $reportUsing, bool $skipDefaultLog = false)
 * @method static \Hypervel\Foundation\Exceptions\Handler respondUsing(callable $callback)
 * @method static \Hypervel\Foundation\Exceptions\Handler shouldRenderJsonWhen((callable(\Hypervel\Http\Request $request, Throwable): bool) $callback)
 * @method static bool shouldReport(Throwable $e)
 * @method static bool shouldStopRetries(Throwable $e)
 * @method static \Hypervel\Foundation\Exceptions\Handler stopIgnoring(array<int, string>|string $exceptions)
 * @method static \Hypervel\Foundation\Exceptions\Handler throttleUsing<TException of Throwable>((callable(TException): (null|\Hypervel\RateLimiter\AdmissionPolicy|\Hypervel\Support\Lottery|void)) $throttleUsing)
 * @method static void assertNothingReported()
 * @method static void assertNotReported<TException of Throwable>(class-string<TException>|\Closure(TException): bool $exception)
 * @method static void assertReported<TException of Throwable>(class-string<TException>|\Closure(TException): bool $exception)
 * @method static void assertReportedCount(int $count)
 * @method static \Hypervel\Contracts\Debug\ExceptionHandler handler()
 * @method static array<int, Throwable> reported()
 * @method static \Hypervel\Support\Testing\Fakes\ExceptionHandlerFake setHandler(\Hypervel\Contracts\Debug\ExceptionHandler $handler)
 * @method static \Hypervel\Support\Testing\Fakes\ExceptionHandlerFake throwFirstReported()
 * @method static \Hypervel\Support\Testing\Fakes\ExceptionHandlerFake throwOnReport()
 *
 * @see \Hypervel\Foundation\Exceptions\Handler
 * @see \Hypervel\Support\Testing\Fakes\ExceptionHandlerFake
 */
class Exceptions extends Facade
{
    /**
     * Replace the bound instance with a fake.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     *
     * @param array<int, class-string<Throwable>>|class-string<Throwable> $exceptions
     */
    #[TestsOnly]
    public static function fake(array|string $exceptions = []): ExceptionHandlerFake
    {
        $exceptionHandler = static::isFake()
            ? static::getFacadeRoot()->handler()
            : static::getFacadeRoot();

        return tap(new ExceptionHandlerFake($exceptionHandler, Arr::wrap($exceptions)), function ($fake) {
            static::swap($fake);
        });
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ExceptionHandler::class;
    }
}
