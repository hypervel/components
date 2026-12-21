<?php

declare(strict_types=1);

namespace Hypervel\Ai\Jobs\Concerns;

use Closure;
use Laravel\SerializableClosure\SerializableClosure;
use Throwable;

trait InvokesQueuedResponseCallbacks
{
    /** @var list<SerializableClosure> */
    protected array $thenCallbacks = [];

    /** @var list<SerializableClosure> */
    protected array $catchCallbacks = [];

    /**
     * Invoke the given Closure then invoke the "then" callbacks.
     */
    protected function withCallbacks(Closure $action): mixed
    {
        $response = $action();

        foreach ($this->thenCallbacks as $callback) {
            $callback($response);
        }

        return $response;
    }

    /**
     * Add a callback to be executed after the agent is invoked.
     */
    public function then(Closure $callback): self
    {
        $this->thenCallbacks[] = new SerializableClosure($callback);

        return $this;
    }

    /**
     * Add a callback to be executed if the job fails.
     */
    public function catch(Closure $callback): self
    {
        $this->catchCallbacks[] = new SerializableClosure($callback);

        return $this;
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $e): void
    {
        foreach ($this->catchCallbacks as $callback) {
            $callback($e);
        }
    }
}
