<?php

declare(strict_types=1);

namespace Hypervel\Queue\Connectors;

use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Queue\DatabaseQueue;
use Hypervel\Queue\Queue;
use Hypervel\Support\Arr;
use SensitiveParameter;

class DatabaseConnector implements ConnectorInterface
{
    /**
     * Create a new connector instance.
     */
    public function __construct(
        protected ConnectionResolverInterface $connections
    ) {
    }

    /**
     * Establish a queue connection.
     */
    public function connect(#[SensitiveParameter] array $config): Queue
    {
        return new DatabaseQueue(
            $this->connections,
            $config['connection'] ?? null,
            $config['table'],
            $config['queue'],
            $config['retry_after'] ?? DatabaseQueue::DEFAULT_RETRY_AFTER,
            Arr::get($config, 'after_commit', false)
        );
    }
}
