<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Pipeline;

use Closure;
use UnitEnum;

interface Pipeline
{
    /**
     * Set the object being sent through the pipeline.
     *
     * @return $this
     */
    public function send(mixed $passable): static;

    /**
     * Set the array of pipes.
     *
     * @return $this
     */
    public function through(mixed $pipes): static;

    /**
     * Push additional pipes onto the pipeline.
     *
     * @return $this
     */
    public function pipe(mixed $pipes): static;

    /**
     * Set the method to call on the pipes.
     *
     * @return $this
     */
    public function via(string $method): static;

    /**
     * Run the pipeline with a final destination callback.
     */
    public function then(Closure $destination): mixed;

    /**
     * Create a reusable closure that receives a value on each invocation.
     *
     * Each invocation reuses the pipeline's configuration, so leave it unchanged
     * while the closure is in use.
     */
    public function toClosure(Closure $destination): Closure;

    /**
     * Run the pipeline and return the result.
     */
    public function thenReturn(): mixed;

    /**
     * Set a final callback to be executed after the pipeline ends regardless of the outcome.
     *
     * @return $this
     */
    public function finally(Closure $callback): static;

    /**
     * Execute the pipeline within a single database transaction.
     *
     * @return $this
     */
    public function withinTransaction(string|UnitEnum|false|null $withinTransaction = null): static;
}
