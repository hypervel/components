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
     * @var null|Channel<array{mixed}>
     */
    protected ?Channel $channel = null;

    public function __construct(
        protected Closure $closure,
        protected float $waitTimeout = 10,
    ) {
        $this->initInstance();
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
        $instance = $this->closure->__invoke();
        $channel = new Channel(1);
        // Keep a pooled false value distinct from a failed channel read.
        $channel->push([$instance]);

        $previous = $this->channel;
        $this->channel = $channel;
        $previous?->close();
    }
}
