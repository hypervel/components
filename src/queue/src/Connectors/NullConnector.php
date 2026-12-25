<?php

declare(strict_types=1);

namespace Hypervel\Queue\Connectors;

use Hypervel\Queue\NullQueue;
use Hypervel\Queue\Queue;
use SensitiveParameter;

class NullConnector implements ConnectorInterface
{
    /**
     * Establish a queue connection.
     */
    public function connect(#[SensitiveParameter] array $config): Queue
    {
        return new NullQueue;
    }
}
