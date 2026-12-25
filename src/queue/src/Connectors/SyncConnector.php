<?php

declare(strict_types=1);

namespace Hypervel\Queue\Connectors;

use Hypervel\Queue\Queue;
use Hypervel\Queue\SyncQueue;
use Hypervel\Support\Arr;
use SensitiveParameter;

class SyncConnector implements ConnectorInterface
{
    /**
     * Establish a queue connection.
     */
    public function connect(#[SensitiveParameter] array $config): Queue
    {
        return new SyncQueue(Arr::get($config, 'after_commit', false));
    }
}
