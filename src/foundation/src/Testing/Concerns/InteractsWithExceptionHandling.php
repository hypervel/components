<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Closure;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Http\Request;
use Hypervel\Support\Testing\Fakes\ExceptionHandlerFake;
use Hypervel\Support\Traits\ReflectsClosures;
use Hypervel\Testing\Assert;
use Hypervel\Validation\ValidationException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

use function get_class;
use function sprintf;

trait InteractsWithExceptionHandling
{
    use ReflectsClosures;

    /**
     * The original exception handler.
     */
    protected ?ExceptionHandler $originalExceptionHandler = null;

    /**
     * Restore exception handling.
     *
     * @return $this
     */
    protected function withExceptionHandling(): static
    {
        if ($this->originalExceptionHandler) {
            $currentExceptionHandler = app(ExceptionHandler::class);

            $currentExceptionHandler instanceof ExceptionHandlerFake
                ? $currentExceptionHandler->setHandler($this->originalExceptionHandler)
                : $this->app->instance(ExceptionHandler::class, $this->originalExceptionHandler);
        }

        return $this;
    }

    /**
     * Only handle the given exceptions via the exception handler.
     *
     * @param list<class-string<Throwable>> $exceptions
     * @return $this
     */
    protected function handleExceptions(array $exceptions): static
    {
        return $this->withoutExceptionHandling($exceptions);
    }

    /**
     * Only handle validation exceptions via the exception handler.
     *
     * @return $this
     */
    protected function handleValidationExceptions(): static
    {
        return $this->handleExceptions([ValidationException::class]);
    }

    /**
     * Disable exception handling for the test.
     *
     * @param list<class-string<Throwable>> $except
     * @return $this
     */
    protected function withoutExceptionHandling(array $except = []): static
    {
        if ($this->originalExceptionHandler === null) {
            $currentExceptionHandler = app(ExceptionHandler::class);

            $this->originalExceptionHandler = $currentExceptionHandler instanceof ExceptionHandlerFake
                ? $currentExceptionHandler->handler()
                : $currentExceptionHandler;
        }

        $exceptionHandler = new class($this->originalExceptionHandler, $except) implements ExceptionHandler, WithoutExceptionHandlingHandler {
            /**
             * Create a new exception handler instance.
             *
             * @param list<class-string<Throwable>> $except
             */
            public function __construct(
                protected ExceptionHandler $originalHandler,
                protected array $except = [],
            ) {
            }

            /**
             * Report or log an exception.
             */
            public function report(Throwable $e, array $context = [], ?string $level = null): void
            {
            }

            /**
             * Determine if the exception should be reported.
             */
            public function shouldReport(Throwable $e): bool
            {
                return false;
            }

            /**
             * Render an exception into an HTTP response.
             *
             * @throws Throwable
             */
            public function render(Request $request, Throwable $e): Response
            {
                foreach ($this->except as $class) {
                    if ($e instanceof $class) {
                        return $this->originalHandler->render($request, $e);
                    }
                }

                if ($e instanceof NotFoundHttpException) {
                    throw new NotFoundHttpException(
                        "{$request->method()} {$request->url()}",
                        $e,
                        $e->getCode()
                    );
                }

                throw $e;
            }

            /**
             * Render an exception to the console.
             */
            public function renderForConsole(OutputInterface $output, Throwable $e): void
            {
                (new ConsoleApplication)->renderThrowable($e, $output);
            }

            /**
             * Determine if a given exception is being reported.
             */
            public function isReporting(Throwable $e): bool
            {
                return false;
            }

            /**
             * Create the complete logging context for an exception.
             */
            public function contextForException(Throwable $e): array
            {
                return $this->originalHandler->contextForException($e);
            }

            /**
             * Create the context for an exception.
             */
            public function buildContextForException(Throwable $e): array
            {
                // Only reporting is disabled; direct logs still need the exception's context.
                return $this->originalHandler->buildContextForException($e);
            }

            /**
             * Register a callback to be called after an HTTP error response is rendered.
             */
            public function afterResponse(callable $callback): void
            {
            }

            /**
             * Determine if jobs should stop retrying for the given exception.
             */
            public function shouldStopRetries(Throwable $e): bool
            {
                // Retry policy is configuration, not exception handling.
                return $this->originalHandler->shouldStopRetries($e);
            }
        };

        $currentExceptionHandler = app(ExceptionHandler::class);

        $currentExceptionHandler instanceof ExceptionHandlerFake
            ? $currentExceptionHandler->setHandler($exceptionHandler)
            : $this->app->instance(ExceptionHandler::class, $exceptionHandler);

        return $this;
    }

    /**
     * Assert that the given callback throws an exception with the given message when invoked.
     *
     * @param class-string<Throwable>|Closure(Throwable): bool $expectedClass
     * @return $this
     */
    protected function assertThrows(Closure $test, string|Closure $expectedClass = Throwable::class, ?string $expectedMessage = null): static
    {
        if ($expectedClass instanceof Closure) {
            $expectedClassCallback = $expectedClass;
            $expectedClass = $this->firstClosureParameterType($expectedClass);
        } else {
            $expectedClassCallback = null;
        }

        try {
            $test();

            $thrown = false;
        } catch (Throwable $exception) {
            $thrown = $exception instanceof $expectedClass && ($expectedClassCallback === null || $expectedClassCallback($exception));

            $actualMessage = $exception->getMessage();
        }

        Assert::assertTrue(
            $thrown,
            sprintf('Failed asserting that exception of type "%s" was thrown.', $expectedClass)
        );

        if (isset($expectedMessage)) {
            Assert::assertStringContainsString($expectedMessage, $actualMessage);
        }

        return $this;
    }

    /**
     * Assert that the given callback does not throw an exception.
     *
     * @return $this
     */
    protected function assertDoesntThrow(Closure $test): static
    {
        try {
            $test();

            $thrown = false;
        } catch (Throwable $exception) {
            $thrown = true;

            $exceptionClass = get_class($exception);
            $exceptionMessage = $exception->getMessage();
        }

        Assert::assertFalse(
            $thrown,
            sprintf('Unexpected exception of type %s with message %s was thrown.', $exceptionClass ?? null, $exceptionMessage ?? null)
        );

        return $this;
    }
}
