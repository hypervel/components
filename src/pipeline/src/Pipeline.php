<?php

declare(strict_types=1);

namespace Hypervel\Pipeline;

use Closure;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Pipeline\Pipeline as PipelineContract;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use RuntimeException;
use Throwable;
use UnitEnum;

use function array_push;
use function array_reduce;
use function array_reverse;
use function explode;
use function func_get_args;
use function function_exists;
use function is_array;
use function is_callable;
use function is_null;
use function is_object;
use function is_string;
use function method_exists;
use function str_contains;

class Pipeline implements PipelineContract, Transient
{
    use Conditionable;
    use Macroable;

    /**
     * The container implementation.
     */
    protected ?Container $container;

    /**
     * The object being passed through the pipeline.
     */
    protected mixed $passable = null;

    /**
     * The array of class pipes.
     *
     * @var array<array-key, mixed>
     */
    protected array $pipes = [];

    /**
     * The method to call on each pipe.
     */
    protected string $method = 'handle';

    /**
     * The final callback to be executed after the pipeline ends regardless of the outcome.
     */
    protected ?Closure $finally = null;

    /**
     * Indicates whether to wrap the pipeline in a database transaction.
     */
    protected string|UnitEnum|false|null $withinTransaction = false;

    /**
     * Create a new class instance.
     */
    public function __construct(?Container $container = null)
    {
        $this->container = $container;
    }

    /**
     * Set the object being sent through the pipeline.
     *
     * @return $this
     */
    public function send(mixed $passable): static
    {
        $this->passable = $passable;

        return $this;
    }

    /**
     * Set the array of pipes.
     *
     * @return $this
     */
    public function through(mixed $pipes): static
    {
        $this->pipes = is_array($pipes) ? $pipes : func_get_args();

        return $this;
    }

    /**
     * Push additional pipes onto the pipeline.
     *
     * @return $this
     */
    public function pipe(mixed $pipes): static
    {
        array_push($this->pipes, ...(is_array($pipes) ? $pipes : func_get_args()));

        return $this;
    }

    /**
     * Set the method to call on the pipes.
     *
     * @return $this
     */
    public function via(string $method): static
    {
        $this->method = $method;

        return $this;
    }

    /**
     * Run the pipeline with a final destination callback.
     */
    public function then(Closure $destination): mixed
    {
        return ($this->toClosure($destination))($this->passable);
    }

    /**
     * Create a reusable closure that receives a value on each invocation.
     *
     * Class middleware resolves inside each call using its container lifetime.
     * Supplied middleware objects and captured closure state remain shared.
     * Transaction and finally callbacks are applied per invocation.
     * Keep this pipeline's configuration unchanged while using the closure.
     */
    public function toClosure(Closure $destination): Closure
    {
        $pipeline = array_reduce(
            array_reverse($this->pipes()),
            $this->carry(),
            $this->prepareDestination($destination)
        );

        if ($this->withinTransaction === false && $this->finally === null) {
            return $pipeline;
        }

        return function (mixed $passable) use ($pipeline): mixed {
            try {
                return $this->withinTransaction !== false
                    ? $this->getContainer()->make('db')->connection($this->withinTransaction)->transaction(fn () => $pipeline($passable))
                    : $pipeline($passable);
            } finally {
                if ($this->finally) {
                    ($this->finally)($passable);
                }
            }
        };
    }

    /**
     * Run the pipeline and return the result.
     */
    public function thenReturn(): mixed
    {
        return $this->then(function ($passable) {
            return $passable;
        });
    }

    /**
     * Set a final callback to be executed after the pipeline ends regardless of the outcome.
     *
     * @return $this
     */
    public function finally(Closure $callback): static
    {
        $this->finally = $callback;

        return $this;
    }

    /**
     * Get the final piece of the Closure onion.
     */
    protected function prepareDestination(Closure $destination): Closure
    {
        return function ($passable) use ($destination) {
            try {
                return $destination($passable);
            } catch (Throwable $e) {
                return $this->handleException($passable, $e);
            }
        };
    }

    /**
     * Get a Closure that represents a slice of the application onion.
     */
    protected function carry(): Closure
    {
        $carryHandler = $this->carryHandler();

        return function ($stack, $pipe) use ($carryHandler) {
            $method = $this->method;
            $parameters = [];

            if ($pipe instanceof PipeDescriptor) {
                $method = $pipe->method ?? $method;
                $parameters = $pipe->parameters;
                $pipe = $pipe->name;
                $isService = true;
            } elseif (is_object($pipe) && is_callable($pipe)) {
                return function ($passable) use ($pipe, $stack) {
                    try {
                        return $pipe($passable, $stack);
                    } catch (Throwable $e) {
                        return $this->handleException($passable, $e);
                    }
                };
            } else {
                // Checking a static callable can autoload its class before an earlier pipe stops the request.
                $isService = is_string($pipe) && ! str_contains($pipe, ':') && ! function_exists($pipe);
            }

            return function ($passable) use ($stack, $pipe, $isService, $method, $parameters, $carryHandler) {
                try {
                    if ($isService) {
                        $pipe = $this->getContainer()->make($pipe);
                    } elseif (! is_object($pipe)) {
                        if (is_callable($pipe)) {
                            return $pipe($passable, $stack);
                        }

                        [$name, $parameters] = $this->parsePipeString($pipe);
                        $pipe = $this->getContainer()->make($name);
                    }

                    // A pipe that takes its value by reference must not replace the passable handed to handleException().
                    $value = $passable;
                    $carry = method_exists($pipe, $method)
                        ? $pipe->{$method}($value, $stack, ...$parameters)
                        : $pipe($value, $stack, ...$parameters);

                    return $carryHandler !== null
                        ? $carryHandler($carry, $passable)
                        : $this->handleCarry($carry);
                } catch (Throwable $e) {
                    return $this->handleException($passable, $e);
                }
            };
        };
    }

    /**
     * Parse full pipe string to get name and parameters.
     *
     * @return array{string, list<string>}
     */
    protected function parsePipeString(string $pipe): array
    {
        $segments = explode(':', $pipe, 2);
        $name = $segments[0];
        $parameters = $segments[1] ?? null;

        if (! is_null($parameters)) {
            $parameters = explode(',', $parameters);
        } else {
            $parameters = [];
        }

        return [$name, $parameters];
    }

    /**
     * Get the array of configured pipes.
     *
     * @return array<array-key, mixed>
     */
    protected function pipes(): array
    {
        return $this->pipes;
    }

    /**
     * Execute each pipeline step within a database transaction.
     *
     * @return $this
     */
    public function withinTransaction(string|UnitEnum|false|null $withinTransaction = null): static
    {
        $this->withinTransaction = $withinTransaction;

        return $this;
    }

    /**
     * Get the container instance.
     */
    protected function getContainer(): Container
    {
        if (! $this->container) {
            throw new RuntimeException('A container instance has not been passed to the Pipeline.');
        }

        return $this->container;
    }

    /**
     * Set the container instance.
     *
     * @return $this
     */
    public function setContainer(Container $container): static
    {
        $this->container = $container;

        return $this;
    }

    /**
     * Get the passable-aware carry handler, or null to call handleCarry().
     *
     * @return null|Closure(mixed, mixed): mixed
     */
    protected function carryHandler(): ?Closure
    {
        return null;
    }

    /**
     * Handle the value returned from each pipe before passing it to the next.
     */
    protected function handleCarry(mixed $carry): mixed
    {
        return $carry;
    }

    /**
     * Handle the given exception.
     *
     * @throws Throwable
     */
    protected function handleException(mixed $passable, Throwable $e): mixed
    {
        throw $e;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
