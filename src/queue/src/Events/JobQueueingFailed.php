<?php

declare(strict_types=1);

namespace Hypervel\Queue\Events;

use Closure;
use JsonException;
use SensitiveParameter;
use Throwable;

use function json_decode;

class JobQueueingFailed
{
    /**
     * Create a new event instance.
     *
     * @param Closure|object|string $job
     * @param null|int $delay the number of seconds the job was delayed
     * @param bool $sendAttempted whether the job was handed to storage or the broker before it failed
     */
    public function __construct(
        public string $connectionName,
        public ?string $queue,
        public object|string $job,
        #[SensitiveParameter]
        public string $payload,
        public ?int $delay,
        public Throwable $exception,
        public bool $sendAttempted = true,
    ) {
    }

    /**
     * Get the decoded job payload.
     *
     * @return array<string, mixed>
     * @throws JsonException
     */
    public function payload(): array
    {
        return json_decode($this->payload, true, flags: JSON_THROW_ON_ERROR);
    }
}
