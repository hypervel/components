<?php

declare(strict_types=1);

namespace Hypervel\Queue\Events;

use stdClass;

use function json_decode;

class JobRetryRequested
{
    /**
     * The decoded job payload.
     *
     * @var null|array<string, mixed>
     */
    protected ?array $payload = null;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public stdClass $job
    ) {
    }

    /**
     * Get the job payload.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $this->payload ??= json_decode($this->job->payload, true);

        return $this->payload;
    }
}
