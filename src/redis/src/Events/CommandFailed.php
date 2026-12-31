<?php

declare(strict_types=1);

namespace Hypervel\Redis\Events;

use Hypervel\Redis\RedisConnection;
use SensitiveParameter;
use Throwable;

class CommandFailed
{
    /**
     * The Redis connection name.
     */
    public string $connectionName;

    /**
     * Create a new event instance.
     *
     * @param array<array-key, mixed> $parameters
     * @param null|float $time duration in milliseconds
     */
    public function __construct(
        public string $command,
        #[SensitiveParameter]
        public array $parameters,
        public Throwable $exception,
        public RedisConnection $connection,
        public ?float $time = null,
    ) {
        $this->connectionName = $connection->getName();
    }
}
