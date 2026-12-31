<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Events;

use Hypervel\Horizon\JobPayload;
use SensitiveParameter;

class RedisEvent
{
    /**
     * The connection name.
     */
    public string $connectionName;

    /**
     * The queue name.
     */
    public string $queue;

    /**
     * The job payload.
     */
    public JobPayload $payload;

    /**
     * Create a new event instance.
     */
    public function __construct(#[SensitiveParameter] string $payload)
    {
        $this->payload = new JobPayload($payload);
    }

    /**
     * Set the connection name.
     *
     * @return $this
     */
    public function connection(string $connectionName): static
    {
        $this->connectionName = $connectionName;

        return $this;
    }

    /**
     * Set the queue name.
     *
     * @return $this
     */
    public function queue(string $queue): static
    {
        $this->queue = $queue;

        return $this;
    }
}
