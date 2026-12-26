<?php

declare(strict_types=1);

namespace Hypervel\Coroutine\Channel;

use Closure;
use Hypervel\Coroutine\Exceptions\ChannelClosedException;
use Hypervel\Coroutine\Exceptions\WaitTimeoutException;
use Hypervel\Engine\Channel;
use Swoole\Coroutine\CanceledException;

class Caller
{
    /**
     * @var Channel<array{mixed}>
     */
    protected Channel $channel;

    public function __construct(
        protected Closure $closure,
        protected float $waitTimeout = 10,
    ) {
        $this->channel = $this->createChannel();
    }

    /**
     * Execute a closure with the pooled instance.
     */
    public function call(Closure $closure): mixed
    {
        $channel = $this->channel;
        $entry = $channel->pop($this->waitTimeout);

        if ($entry === false) {
            if ($channel->wasCanceled()) {
                throw new CanceledException('Waiting for the pooled instance was canceled.');
            }

            if ($channel->isClosed()) {
                throw new ChannelClosedException('The channel was closed.');
            }

            throw new WaitTimeoutException('The instance pop from channel timeout.');
        }

        try {
            return $closure($entry[0]);
        } finally {
            $channel->push($entry);
        }
    }

    /**
     * Initialize or reinitialize the pooled instance.
     */
    public function initInstance(): void
    {
        $channel = $this->createChannel();

        $previous = $this->channel;
        $this->channel = $channel;
        $previous->close();
    }

    /**
     * Create a channel holding a new instance.
     *
     * @return Channel<array{mixed}>
     */
    private function createChannel(): Channel
    {
        $instance = $this->closure->__invoke();
        $channel = new Channel(1);
        // Keep a pooled false value distinct from a failed channel read.
        $channel->push([$instance]);

        return $channel;
    }
}
