<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Hypervel\Contracts\Container\Transient;
use Hypervel\Database\StreamClosedException;

class StreamContext implements Transient
{
    public ?ChunkStream $chunks = null;

    public bool $closed = false;

    public bool $retried = false;

    /**
     * Share execution state without retaining the stream's owning iterator.
     */
    public function __construct(public Response $response)
    {
    }

    /**
     * Stop delivery and join the current attempt before releasing its resources.
     */
    public function close(): void
    {
        $this->closed = true;

        try {
            $this->chunks?->close();
        } finally {
            $this->chunks = null;
        }
    }

    /**
     * Prevent buffered packets from escaping after the operation is closed.
     */
    public function ensureOpen(): void
    {
        if ($this->closed) {
            throw new StreamClosedException('The ClickHouse response stream is closed.');
        }
    }
}
