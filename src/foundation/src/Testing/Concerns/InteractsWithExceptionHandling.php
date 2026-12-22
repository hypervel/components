<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Closure;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Foundation\Testing\PassthroughExceptionHandler;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\Testing\Fakes\ExceptionHandlerFake;
use Hypervel\Support\Traits\ReflectsClosures;
use Hypervel\Testing\Assert;
use Hypervel\Validation\ValidationException;
use Throwable;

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
        if ($this->originalExceptionHandler !== null) {
            $this->replaceExceptionHandler(app(ExceptionHandler::class), $this->originalExceptionHandler);
            $this->originalExceptionHandler = null;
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
        $currentExceptionHandler = app(ExceptionHandler::class);
        $this->originalExceptionHandler ??= $currentExceptionHandler instanceof ExceptionHandlerFake
            ? $currentExceptionHandler->handler()
            : $currentExceptionHandler;

        // @TODO: Inline as Laravel's anonymous class again once the minimum supported PHPStan reads PHPDoc on anonymous classes declared in traits used from other files.
        $exceptionHandler = new PassthroughExceptionHandler($this->originalExceptionHandler, $except);

        $this->replaceExceptionHandler($currentExceptionHandler, $exceptionHandler);

        return $this;
    }

    /**
     * Replace the handler without displacing an active exception fake.
     */
    private function replaceExceptionHandler(ExceptionHandler $current, ExceptionHandler $replacement): void
    {
        if ($current instanceof ExceptionHandlerFake) {
            $current->setHandler($replacement);
        } else {
            Exceptions::clearResolvedInstance();
            $this->app->instance(ExceptionHandler::class, $replacement);
        }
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

            $exceptionClass = $exception::class;
            $exceptionMessage = $exception->getMessage();
        }

        Assert::assertFalse(
            $thrown,
            sprintf('Unexpected exception of type %s with message %s was thrown.', $exceptionClass ?? null, $exceptionMessage ?? null)
        );

        return $this;
    }
}
