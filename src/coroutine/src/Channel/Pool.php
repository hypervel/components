<?php

declare(strict_types=1);

namespace Hypervel\Coroutine\Channel;

use Hypervel\Engine\Channel;
use SplQueue;

/**
 * A singleton pool for reusing Channel instances.
 *
 * @extends SplQueue<Channel<mixed>>
 */
class Pool extends SplQueue
{
    protected static ?Pool $instance = null;

    /**
     * Get the singleton instance.
     */
    public static function getInstance(): self
    {
        return static::$instance ??= new self;
    }

    /**
     * Get a channel from the pool, or create a new one if empty.
     *
     * @return Channel<mixed>
     */
    public function get(): Channel
    {
        return $this->isEmpty() ? new Channel(1) : $this->pop();
    }

    /**
     * Release a channel back to the pool.
     *
     * @param Channel<mixed> $channel
     */
    public function release(Channel $channel): void
    {
        $channel->errCode = 0;
        $this->push($channel);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        if (static::$instance === null) {
            return;
        }

        while (! static::$instance->isEmpty()) {
            static::$instance->pop()->close();
        }

        static::$instance = null;
    }
}
