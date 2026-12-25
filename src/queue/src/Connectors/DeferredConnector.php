<?php

declare(strict_types=1);

namespace Hypervel\Queue\Connectors;

use Closure;
use Hypervel\Queue\DeferredQueue;
use Hypervel\Queue\Queue;
use Hypervel\Support\Arr;
use SensitiveParameter;

class DeferredConnector implements ConnectorInterface
{
    /**
     * Create a new deferred connector instance.
     */
    public function __construct(
        protected ?Closure $exceptionCallback = null
    ) {
    }

    /**
     * Establish a queue connection.
     */
    public function connect(#[SensitiveParameter] array $config): Queue
    {
        return (new DeferredQueue(Arr::get($config, 'after_commit', true)))
            ->setExceptionCallback($this->exceptionCallback);
    }
}
