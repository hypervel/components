<?php

declare(strict_types=1);

namespace Hypervel\Queue\Events;

use Closure;
use JsonException;
use SensitiveParameter;

use function json_decode;

class JobQueued
{
    /**
     * Create a new event instance.
     *
     * @param Closure|object|string $job
     * @param null|int $delay the number of seconds the job was delayed
     */
    public function __construct(
        public string $connectionName,
        public ?string $queue,
        public mixed $id,
        public object|string $job,
        #[SensitiveParameter]
        public string $payload,
        public ?int $delay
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
