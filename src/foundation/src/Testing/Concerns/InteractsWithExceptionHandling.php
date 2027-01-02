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
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\IncompleteTest;
use PHPUnit\Framework\SkippedTest;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function is_a;
use function sprintf;
use function str_contains;

trait InteractsWithExceptionHandling
{
    use ReflectsClosures;

    /**
     * Restore exception handling.
     *
     * @return $this
     */
    protected function withExceptionHandling(): static
    {
        if (! $this->app->resolved(ExceptionHandler::class)) {
            return $this;
        }

        $current = $this->app->make(ExceptionHandler::class);
        $handler = $current instanceof ExceptionHandlerFake ? $current->handler() : $current;
        if ($handler instanceof PassthroughExceptionHandler) {
            $this->replaceExceptionHandler($current, $handler->originalHandler);
        }

        return $this;
    }

    /**
     * Disable exception handling for the test.
     *
     * @param list<class-string<Throwable>> $except
     * @return $this
     */
    protected function withoutExceptionHandling(array $except = []): static
    {
        $current = $this->app->make(ExceptionHandler::class);
        $handler = $current instanceof ExceptionHandlerFake ? $current->handler() : $current;
        $original = $handler instanceof PassthroughExceptionHandler ? $handler->originalHandler : $handler;

        $this->replaceExceptionHandler($current, new PassthroughExceptionHandler($original, $except));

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
     * @template TException of Throwable
     *
     * @param class-string<TException>|Closure(TException): bool $expectedClass
     * @return $this
     */
    protected function assertThrows(Closure $test, string|Closure $expectedClass, ?string $expectedMessage = null): static
    {
        if ($expectedMessage === '') {
            throw new InvalidArgumentException('Use an exception predicate to check for an empty message.');
        }

        if ($expectedClass instanceof Closure) {
            $predicate = $expectedClass;
            /** @var class-string<TException> $type */
            $type = $this->firstClosureParameterType($predicate);
        } else {
            $predicate = null;
            $type = $expectedClass;
        }

        try {
            $test();
        } catch (Throwable $exception) {
            if ($exception instanceof SkippedTest
                || $exception instanceof IncompleteTest
                || ($exception instanceof AssertionFailedError && ! is_a($type, AssertionFailedError::class, true))
                // @phpstan-ignore hypervel.cancellation.exactType (tests can inspect an exception wrapping cancellation)
                || ($exception instanceof CanceledException && ! is_a($type, CanceledException::class, true))
            ) {
                throw $exception;
            }

            $failure = match (true) {
                ! $exception instanceof $type => sprintf('Expected %s, got %s.', $type, $exception::class),
                $predicate !== null && $predicate($exception) !== true => "The predicate rejected the thrown {$type}.",
                $expectedMessage !== null && ! str_contains($exception->getMessage(), $expectedMessage) => "The exception message did not contain [{$expectedMessage}].",
                default => null,
            };

            if ($failure !== null) {
                throw new AssertionFailedError($failure, 0, $exception);
            }

            $this->addToAssertionCount(1);

            return $this;
        }

        Assert::fail("Expected {$type}, but nothing was thrown.");
    }
}
