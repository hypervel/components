<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Closure;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Pipeline\Pipeline as BasePipeline;
use ReflectionMethod;
use Throwable;

use function Hypervel\Support\throw_with_previous;
use function method_exists;

/**
 * This extended pipeline catches any exceptions that occur during each slice.
 *
 * The exceptions are converted to HTTP responses for proper middleware handling.
 */
class Pipeline extends BasePipeline
{
    /**
     * Get the passable-aware carry handler, or null when a subclass overrides handleCarry().
     *
     * @return null|Closure(mixed, mixed): mixed
     */
    protected function carryHandler(): ?Closure
    {
        if (static::class === self::class
            || (new ReflectionMethod($this, 'handleCarry'))->class === self::class
        ) {
            return $this->convertCarry(...);
        }

        return null;
    }

    /**
     * Handle the value returned from each pipe before passing it to the next.
     */
    protected function handleCarry(mixed $carry): mixed
    {
        return $this->convertCarry($carry);
    }

    /**
     * Convert a Responsable carry value using the invocation request when available.
     */
    private function convertCarry(mixed $carry, mixed $passable = null): mixed
    {
        // Built-in Responsable responses return themselves, so skip resolving Request per middleware layer.
        if (! $carry instanceof Responsable
            || $carry::class === JsonResponse::class
            || $carry::class === RedirectResponse::class
        ) {
            return $carry;
        }

        return $carry->toResponse(
            $passable instanceof Request ? $passable : $this->getContainer()->make(Request::class)
        );
    }

    /**
     * Handle the given exception.
     *
     * @throws Throwable
     */
    protected function handleException(mixed $passable, Throwable $e): mixed
    {
        $container = $this->getContainer();

        if (! $container->bound(ExceptionHandler::class)
            || ! $passable instanceof Request) {
            throw $e;
        }

        try {
            $handler = $container->make(ExceptionHandler::class);

            $handler->report($e);

            $response = $handler->render($passable, $e);

            if (method_exists($response, 'withException')) {
                $response->withException($e);
            }

            $carryHandler = $this->carryHandler();

            return $carryHandler !== null
                ? $carryHandler($response, $passable)
                : $this->handleCarry($response);
        } catch (Throwable $failure) {
            throw_with_previous($failure, $e);
        }
    }
}
