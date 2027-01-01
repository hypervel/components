<?php

declare(strict_types=1);

namespace Hypervel\Support\Testing\Fakes;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Foundation\Testing\Concerns\WithoutExceptionHandlingHandler;
use Hypervel\Http\Request;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\MatchesExceptionTypes;
use PHPUnit\Framework\Assert as PHPUnit;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use WeakMap;

use function array_any;
use function array_map;
use function count;
use function implode;
use function is_string;
use function sprintf;

/**
 * @mixin Handler
 */
class ExceptionHandlerFake implements ExceptionHandler, Fake
{
    use ForwardsCalls;
    use MatchesExceptionTypes;

    private const string DECISIONS_CONTEXT_KEY = '__support.fake_exception_decisions';

    /**
     * All of the exceptions that have been reported.
     *
     * @var list<Throwable>
     */
    protected array $reported = [];

    /**
     * If the fake should throw exceptions when they are reported.
     */
    protected bool $throwOnReport = false;

    /**
     * Create a new exception handler fake.
     *
     * @param array<int, class-string<Throwable>> $exceptions
     */
    public function __construct(
        protected ExceptionHandler $handler,
        protected array $exceptions = [],
    ) {
    }

    /**
     * Get the underlying handler implementation.
     */
    public function handler(): ExceptionHandler
    {
        return $this->handler;
    }

    /**
     * Assert if an exception of the given type has been reported.
     *
     * @template TException of Throwable
     *
     * @param class-string<TException>|(Closure(TException): bool) $exception
     */
    public function assertReported(Closure|string $exception): void
    {
        [$class, $reported] = $this->findReportedException($exception);

        PHPUnit::assertTrue($reported, "The expected [{$class}] exception was not reported.");
    }

    /**
     * Assert the number of exceptions that have been reported.
     */
    public function assertReportedCount(int $count): void
    {
        $total = count($this->reported);

        PHPUnit::assertSame(
            $count,
            $total,
            "The total number of exceptions reported was {$total} instead of {$count}."
        );
    }

    /**
     * Assert if an exception of the given type has not been reported.
     *
     * @template TException of Throwable
     *
     * @param class-string<TException>|(Closure(TException): bool) $exception
     *
     * @throws ExpectationFailedException
     */
    public function assertNotReported(Closure|string $exception): void
    {
        [$class, $reported] = $this->findReportedException($exception);

        try {
            PHPUnit::assertFalse($reported);
        } catch (ExpectationFailedException) {
            throw new ExpectationFailedException("The expected [{$class}] exception was reported.");
        }
    }

    /**
     * Get the expected exception class and whether a matching exception was reported.
     *
     * @template TException of Throwable
     *
     * @param class-string<TException>|(Closure(TException): bool) $exception
     * @return array{string, bool}
     */
    private function findReportedException(Closure|string $exception): array
    {
        $types = is_string($exception) ? [$exception] : self::exceptionTypes($exception, 1);
        $class = implode('|', array_map(static fn (string|array $type): string => is_string($type) ? $type : implode('&', $type), $types));

        foreach ($this->reported as $reported) {
            if (! self::matchesException($reported, $types)) {
                continue;
            }

            // @phpstan-ignore argument.type (matchesException checked the predicate's parameter type)
            if (is_string($exception) || $exception($reported) === true) {
                return [$class, true];
            }
        }

        return [$class, false];
    }

    /**
     * Assert nothing has been reported.
     */
    public function assertNothingReported(): void
    {
        PHPUnit::assertEmpty(
            $this->reported,
            sprintf(
                'The following exceptions were reported: %s.',
                implode(', ', array_map(get_class(...), $this->reported)),
            ),
        );
    }

    /**
     * Report or log an exception.
     *
     * @throws Throwable
     */
    public function report(Throwable $e, array $context = [], ?string $level = null): void
    {
        $decisions = $this->decisions();
        if (! isset($decisions[$e])) {
            $handler = $this->handler;
            $mapped = $handler instanceof Handler ? $handler->mapForReporting($e) : $e;
            if (! $this->isFakedException($mapped)) {
                $handler->report($e, $context, $level);

                return;
            }

            if ($handler instanceof Handler) {
                $accepted = $handler->admitForReporting($e, $mapped, $decisions);
            } else {
                $accepted = $decisions[$e] = $this->runningWithoutExceptionHandling() || $handler->shouldReport($e);
            }

            if ($accepted) {
                $this->reported[] = $mapped;
            }
        }

        if ($this->throwOnReport && $decisions[$e]) {
            throw $e;
        }
    }

    /**
     * Determine if the given exception is faked.
     */
    protected function isFakedException(Throwable $e): bool
    {
        return $this->exceptions === [] || array_any($this->exceptions, static fn (string $type): bool => $e instanceof $type);
    }

    /**
     * Determine if the exception should be reported.
     */
    public function shouldReport(Throwable $e): bool
    {
        $decisions = $this->decisions();
        if (isset($decisions[$e])) {
            return $decisions[$e];
        }

        if (! $this->handler instanceof Handler) {
            return $this->runningWithoutExceptionHandling() || $this->handler->shouldReport($e);
        }

        $mapped = $this->handler->mapForReporting($e);

        return $this->isFakedException($mapped)
            ? $this->handler->shouldReportMapped($mapped, $decisions)
            : $this->handler->shouldReport($e);
    }

    /**
     * @return WeakMap<Throwable, bool>
     */
    private function decisions(): WeakMap
    {
        $fakes = CoroutineContext::getOrSet(self::DECISIONS_CONTEXT_KEY, static fn (): WeakMap => new WeakMap);

        return $fakes[$this] ??= new WeakMap;
    }

    /**
     * Determine if the handler is running without exception handling.
     */
    protected function runningWithoutExceptionHandling(): bool
    {
        return $this->handler instanceof WithoutExceptionHandlingHandler;
    }

    /**
     * Render an exception into an HTTP response.
     */
    public function render(Request $request, Throwable $e): Response
    {
        return $this->handler->render($request, $e);
    }

    /**
     * Render an exception to the console.
     */
    public function renderForConsole(OutputInterface $output, Throwable $e): void
    {
        $this->handler->renderForConsole($output, $e);
    }

    /**
     * Register a callback to be called after an HTTP error response is rendered.
     */
    public function afterResponse(callable $callback): void
    {
        $this->handler->afterResponse($callback);
    }

    /**
     * Throw exceptions when they are reported.
     *
     * @return $this
     */
    public function throwOnReport(): static
    {
        $this->throwOnReport = true;

        return $this;
    }

    /**
     * Throw the first reported exception.
     *
     * @return $this
     *
     * @throws Throwable
     */
    public function throwFirstReported(): static
    {
        foreach ($this->reported as $e) {
            throw $e;
        }

        return $this;
    }

    /**
     * Get the exceptions that have been reported.
     *
     * @return list<Throwable>
     */
    public function reported(): array
    {
        return $this->reported;
    }

    /**
     * Set the "original" handler that should be used by the fake.
     *
     * @return $this
     */
    public function setHandler(ExceptionHandler $handler): static
    {
        $this->handler = $handler;

        return $this;
    }

    /**
     * Determine if a given exception is being reported.
     */
    public function isReporting(Throwable $e): bool
    {
        return $this->handler->isReporting($e);
    }

    /**
     * Create the complete logging context for an exception.
     */
    public function contextForException(Throwable $e): array
    {
        return $this->handler->contextForException($e);
    }

    /**
     * Create the context for an exception.
     */
    public function buildContextForException(Throwable $e): array
    {
        return $this->handler->buildContextForException($e);
    }

    /**
     * Determine if jobs should stop retrying for the given exception.
     */
    public function shouldStopRetries(Throwable $e): bool
    {
        return $this->handler->shouldStopRetries($e);
    }

    /**
     * Handle dynamic method calls to the handler.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardCallTo($this->handler, $method, $parameters);
    }
}
