<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use BadMethodCallException;
use Closure;
use Hypervel\Container\NativeInvoker;

use function array_values;
use function sprintf;

abstract class Controller
{
    /**
     * The middleware registered on the controller.
     *
     * @var list<array{middleware: Closure|string, options: array<string, mixed>}>
     */
    protected array $middleware = [];

    /**
     * Register middleware on the controller.
     *
     * @param array<int, Closure|string>|Closure|string $middleware
     * @param array<string, mixed> $options
     */
    public function middleware(Closure|array|string $middleware, array $options = []): ControllerMiddlewareOptions
    {
        foreach ((array) $middleware as $m) {
            $this->middleware[] = [
                'middleware' => $m,
                'options' => &$options,
            ];
        }

        return new ControllerMiddlewareOptions($options);
    }

    /**
     * Get the middleware assigned to the controller.
     *
     * @return list<array{middleware: Closure|string, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    /**
     * Execute an action on the controller.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function callAction(string $method, array $parameters): mixed
    {
        return $parameters === []
            ? $this->{$method}()
            : NativeInvoker::call($this->{$method}(...), array_values($parameters));
    }

    /**
     * Handle calls to missing methods on the controller.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        throw new BadMethodCallException(sprintf(
            'Method %s::%s does not exist.',
            static::class,
            $method
        ));
    }
}
