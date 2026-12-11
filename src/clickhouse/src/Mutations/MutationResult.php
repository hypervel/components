<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Mutations;

use Hypervel\Contracts\Container\Transient;

readonly class MutationResult implements Transient
{
    /**
     * Capture command acknowledgement without inventing a system.mutations ID.
     */
    public function __construct(
        protected string $queryId,
        protected MutationSync $synchronization,
        protected string $command,
        protected bool $acknowledged,
    ) {
    }

    /**
     * Get the HTTP query identifier, not a system.mutations identifier.
     */
    public function queryId(): string
    {
        return $this->queryId;
    }

    /**
     * Get the requested replica synchronization policy.
     */
    public function synchronization(): MutationSync
    {
        return $this->synchronization;
    }

    /**
     * Get the builder's command before execution hooks, without interpolating data.
     */
    public function command(): string
    {
        return $this->command;
    }

    /**
     * Determine whether the server acknowledged the command.
     */
    public function acknowledged(): bool
    {
        return $this->acknowledged;
    }

    /**
     * Determine whether acknowledgement followed the requested synchronization.
     */
    public function waited(): bool
    {
        return $this->acknowledged && $this->synchronization !== MutationSync::Async;
    }
}
