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

use function array_merge;
use function array_pad;
use function array_push;
use function array_reduce;
use function array_reverse;
use function explode;
use function func_get_args;
use function is_array;
use function is_callable;
use function is_null;
use function is_object;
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
        return function ($stack, $pipe) {
            return function ($passable) use ($stack, $pipe) {
                try {
                    $method = $this->method;

                    if ($pipe instanceof PipeDescriptor) {
                        $method = $pipe->method ?? $method;
                        $instance = $this->getContainer()->make($pipe->name);

                        // Most middleware take no parameters, so the usual pipe is called without building and unpacking an argument list.
                        if ($pipe->parameters === []) {
                            // A pipe that takes its value by reference must not replace the passable handed to handleException().
                            $value = $passable;

                            return $this->handleCarry(
                                method_exists($instance, $method)
                                    ? $instance->{$method}($value, $stack)
                                    : $instance($value, $stack)
                            );
                        }

                        $parameters = array_merge([$passable, $stack], $pipe->parameters);
                        $pipe = $instance;
                    } elseif (is_callable($pipe)) {
                        // If the pipe is a callable, then we will call it directly, but otherwise we
                        // will resolve the pipes out of the dependency container and call it with
                        // the appropriate method and arguments, returning the results back out.
                        return $pipe($passable, $stack);
                    } elseif (! is_object($pipe)) {
                        // Only pipes written as 'name:arg,arg' carry parameters, so the
                        // parse is skipped for the common parameterless case.
                        if (str_contains($pipe, ':')) {
                            [$name, $parameters] = $this->parsePipeString($pipe);
                            $parameters = array_merge([$passable, $stack], $parameters);
                        } else {
                            $name = $pipe;
                            $parameters = [$passable, $stack];
                        }

                        // If the pipe is a string we will parse the string and resolve the class out
                        // of the dependency injection container. We can then build a callable and
                        // execute the pipe function giving in the parameters that are required.
                        $pipe = $this->getContainer()->make($name);
                    } else {
                        // If the pipe is already an object we'll just make a callable and pass it to
                        // the pipe as-is. There is no need to do any extra parsing and formatting
                        // since the object we're given was already a fully instantiated object.
                        $parameters = [$passable, $stack];
                    }

                    $carry = method_exists($pipe, $method)
                        ? $pipe->{$method}(...$parameters)
                        : $pipe(...$parameters);

                    return $this->handleCarry($carry);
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
        [$name, $parameters] = array_pad(explode(':', $pipe, 2), 2, null);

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
