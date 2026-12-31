<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Foundation\Testing\Concerns\WithoutExceptionHandlingHandler;
use Hypervel\Http\Request;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * @internal
 */
final readonly class PassthroughExceptionHandler implements ExceptionHandler, WithoutExceptionHandlingHandler
{
    /**
     * Create a new exception handler instance.
     *
     * @param list<class-string<Throwable>> $except
     */
    public function __construct(
        public ExceptionHandler $originalHandler,
        private array $except = [],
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
}
