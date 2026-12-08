<?php

declare(strict_types=1);

namespace Hypervel\Pipeline;

use Closure;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Pipeline\Hub as HubContract;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use InvalidArgumentException;

use function call_user_func;

class Hub implements HubContract
{
    /**
     * The container implementation.
     */
    protected ?Container $container;

    /**
     * All of the available pipelines.
     *
     * @var array<string, Closure>
     */
    protected array $pipelines = [];

    /**
     * Create a new Hub instance.
     */
    public function __construct(?Container $container = null)
    {
        $this->container = $container;
    }

    /**
     * Define the default named pipeline.
     *
     * The callback persists on the singleton Hub for the worker lifetime and
     * is executed on every subsequent Hub::pipe() call that does not specify
     * a pipeline name. Per-request registration races across coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function defaults(Closure $callback): void
    {
        $this->pipeline('default', $callback);
    }

    /**
     * Define a new named pipeline.
     *
     * The callback persists on the singleton Hub for the worker lifetime and
     * is executed on every subsequent Hub::pipe() call for this name.
     * Per-request registration races across coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function pipeline(string $name, Closure $callback): void
    {
        $this->pipelines[$name] = $callback;
    }

    /**
     * Send an object through one of the available pipelines.
     */
    public function pipe(mixed $object, ?string $pipeline = null): mixed
    {
        $pipeline = $pipeline === null || $pipeline === '' ? 'default' : $pipeline;

        if (! isset($this->pipelines[$pipeline])) {
            throw new InvalidArgumentException("Pipeline [{$pipeline}] is not defined.");
        }

        return call_user_func(
            $this->pipelines[$pipeline],
            new Pipeline($this->container),
            $object
        );
    }

    /**
     * Get the container instance used by the hub.
     */
    public function getContainer(): ?Container
    {
        return $this->container;
    }

    /**
     * Set the container instance used by the hub.
     *
     * Swaps the container on the singleton Hub used by every coroutine;
     * per-request use races across coroutines and breaks every concurrent
     * pipeline dispatch.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setContainer(Container $container): static
    {
        $this->container = $container;

        return $this;
    }
}
